<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Mail\ReminderMail;
use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\CustomerReminder;
use App\Models\Installment;
use App\Models\InstallmentPlan;
use App\Models\Journal;
use App\Models\LateInterestCharge;
use App\Models\PaymentInstrument;
use App\Models\User;
use App\Support\AccountMap;
use App\Support\Money;
use App\Support\PrintLang;
use App\Support\PrintPdf as Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Collections: late interest, relances, doubtful customers, bounced cheques.
 */
class CollectionService
{
    private static function r(float $n): float
    {
        return round($n, Money::SCALE);
    }

    // =========================================================== late interest

    /**
     * Interest each overdue installment of a plan has run up since it fell due
     * (after the grace period) or since it was last charged:
     *   open amount × annual rate × days / 365.
     */
    public static function interestPreview(InstallmentPlan $plan, ?Carbon $asOf = null): array
    {
        $p = CompanyProfile::current();
        $rate = (float) $p->late_interest_rate;
        $grace = (int) ($p->late_payment_grace_days ?? 0);
        $asOf = ($asOf ?? now())->copy()->startOfDay();
        $lines = [];
        foreach ($plan->installments()->where('is_interest', false)->get() as $i) {
            $open = $i->remainingAmount();
            if ($open <= 0 || $rate <= 0) {
                continue;
            }
            $start = $i->due_date->copy()->addDays($grace);
            if ($i->interest_charged_until && $i->interest_charged_until->gt($start)) {
                $start = $i->interest_charged_until->copy();
            }
            $days = (int) $start->diffInDays($asOf, false);
            if ($days <= 0) {
                continue;
            }
            $lines[] = ['installment_id' => $i->id, 'sequence' => $i->sequence, 'due_date' => $i->due_date->toDateString(),
                'open' => $open, 'from' => $start->toDateString(), 'to' => $asOf->toDateString(), 'days' => $days,
                'interest' => self::r($open * $rate / 100 * $days / 365)];
        }

        return ['plan_id' => $plan->id, 'rate' => $rate, 'lines' => $lines, 'total' => self::r(array_sum(array_column($lines, 'interest')))];
    }

    /**
     * Bill the interest: a new installment on the plan, due today, and
     *   Dr Customer / Cr Late interest income.
     */
    public static function chargeInterest(InstallmentPlan $plan, User $user): LateInterestCharge
    {
        if (! $plan->customer_id || $plan->status !== InstallmentPlan::STATUS_ACTIVE) {
            throw new InvalidTransition('Late interest is charged on active customer plans only.');
        }
        $preview = self::interestPreview($plan);
        if ($preview['total'] <= 0) {
            throw new InvalidTransition((float) CompanyProfile::current()->late_interest_rate <= 0
                ? 'Late interest is off: set its rate in Localisation.'
                : 'No late interest to charge on this plan.');
        }

        return DB::transaction(function () use ($plan, $user, $preview) {
            $installment = Installment::create([
                'plan_id' => $plan->id,
                'sequence' => (int) $plan->installments()->max('sequence') + 1,
                'due_date' => now()->toDateString(),
                'amount' => $preview['total'],
                'is_interest' => true,
                'notes' => 'Intérêts de retard',
            ]);
            $plan->update(['total_amount' => self::r((float) $plan->total_amount + $preview['total'])]);
            foreach ($preview['lines'] as $l) {
                Installment::whereKey($l['installment_id'])->update(['interest_charged_until' => $l['to']]);
            }
            $number = DocumentService::nextNumber('ND', LateInterestCharge::class);
            $entry = AccountingService::post(
                lines: [
                    ['account' => AccountMap::code($plan->customer?->is_doubtful ? 'doubtful_receivable' : 'receivable'), 'debit' => $preview['total'], 'label' => "Intérêts de retard {$number}"],
                    ['account' => AccountMap::code('late_interest_income'), 'credit' => $preview['total'], 'label' => "Intérêts de retard {$number}"],
                ],
                user: $user,
                memo: "Note de débit {$number} — intérêts de retard {$plan->number}",
                referenceType: 'late_interest', referenceId: $plan->id,
                journalCode: Journal::SALES,
            );

            return LateInterestCharge::create([
                'number' => $number, 'plan_id' => $plan->id, 'installment_id' => $installment->id,
                'customer_id' => $plan->customer_id, 'amount' => $preview['total'], 'rate' => $preview['rate'],
                'details' => $preview['lines'], 'journal_entry_id' => $entry->id, 'created_by' => $user->id,
            ]);
        });
    }

    // ================================================================ relances

    /** Relance level for a number of days overdue (0 = none yet). */
    public static function levelFor(int $days): int
    {
        $thresholds = CompanyProfile::current()->dunning_days ?: [7, 30, 60];
        $level = 0;
        foreach (array_values($thresholds) as $i => $t) {
            if ($days >= (int) $t) {
                $level = $i + 1;
            }
        }

        return $level;
    }

    /** Customers who should get a relance now, with the suggested level. */
    public static function dunningCandidates(): array
    {
        $repeat = (int) (CompanyProfile::current()->dunning_repeat_days ?: 15);
        $out = [];
        foreach (Customer::where('is_active', true)->orderBy('name')->get() as $c) {
            $overdue = array_values(array_filter(CustomerCreditService::openItems($c), fn ($i) => $i['days_overdue'] > 0));
            if (! $overdue) {
                continue;
            }
            $oldest = max(array_column($overdue, 'days_overdue'));
            $level = self::levelFor($oldest);
            if ($level === 0) {
                continue;
            }
            $last = CustomerReminder::where('customer_id', $c->id)->orderByDesc('id')->first();
            $due = ! $last || $last->level < $level || $last->created_at->lt(now()->subDays($repeat));
            $out[] = [
                'customer_id' => $c->id, 'name' => $c->name, 'email' => $c->email, 'phone' => $c->phone,
                'level' => $level, 'oldest_days' => $oldest,
                'amount_overdue' => self::r(array_sum(array_column($overdue, 'open'))),
                'last_reminder' => $last ? ['level' => (int) $last->level, 'date' => $last->created_at->toDateString()] : null,
                'due' => $due,
            ];
        }

        return $out;
    }

    public static function createReminder(Customer $c, User $user, ?int $level = null): CustomerReminder
    {
        $overdue = array_values(array_filter(CustomerCreditService::openItems($c), fn ($i) => $i['days_overdue'] > 0));
        if (! $overdue) {
            throw new InvalidTransition('This customer has nothing overdue.');
        }
        $oldest = max(array_column($overdue, 'days_overdue'));

        return CustomerReminder::create([
            'customer_id' => $c->id,
            'level' => max(1, min(3, $level ?? self::levelFor($oldest))),
            'amount_overdue' => self::r(array_sum(array_column($overdue, 'open'))),
            'oldest_days' => $oldest,
            'items' => $overdue,
            'channels' => [],
            'created_by' => $user->id,
        ]);
    }

    /** The message in French, for the email and the SMS. */
    public static function reminderText(CustomerReminder $r): string
    {
        [$amount, $name] = self::reminderValues($r);

        return strtr(self::reminderTemplate($r), ['{a}' => $amount, '{b}' => $name]);
    }

    /** @return array{string,string} what fills {a} and {b}: the amount and our name */
    private static function reminderValues(CustomerReminder $r): array
    {
        $company = CompanyProfile::current();

        return [number_format((float) $r->amount_overdue, 3, ',', ' '), $company->legal_name ?: $company->trade_name ?: 'Notre société'];
    }

    private static function reminderTemplate(CustomerReminder $r): string
    {
        return match ((int) $r->level) {
            1 => "Madame, Monsieur,\n\nSauf erreur de notre part, la somme de {a} TND reste impayée à ce jour. Nous vous remercions de bien vouloir procéder à son règlement dans les meilleurs délais.\n\nSi votre paiement a été effectué entre-temps, merci de ne pas tenir compte de ce rappel.\n\n{b}",
            2 => "Madame, Monsieur,\n\nMalgré notre premier rappel, la somme de {a} TND demeure impayée. Nous vous prions de régulariser votre situation sous huit jours.\n\n{b}",
            default => "Madame, Monsieur,\n\nMalgré nos relances, la somme de {a} TND reste due. Par la présente, nous vous mettons en demeure de la régler sous huit jours à compter de la réception de ce courrier. À défaut, nous engagerons les procédures de recouvrement prévues par la loi.\n\n{b}",
        };
    }

    public static function reminderPdf(CustomerReminder $r): string
    {
        return Pdf::loadView('reports.reminder-letter', [
            'r' => $r->loadMissing('customer'), 'company' => CompanyProfile::current(),
            'text' => PrintLang::paragraphs(self::reminderTemplate($r), ...self::reminderValues($r)),
        ])->output();
    }

    /**
     * Send by the chosen channels. Email uses the mail settings; SMS needs a
     * gateway URL (with {to} and {message}) in Localisation; the letter is
     * the PDF to print. Each channel's result is stored on the reminder.
     */
    public static function sendReminder(CustomerReminder $r, array $channels): CustomerReminder
    {
        $r->loadMissing('customer');
        $c = $r->customer;
        $done = $r->channels ?? [];
        $errors = [];
        $text = self::reminderText($r);
        $company = CompanyProfile::current();

        foreach (array_unique($channels) as $ch) {
            if ($ch === 'email') {
                if (! $c->email) {
                    $errors[] = 'No email address for this customer.';
                    continue;
                }
                try {
                    Mail::to($c->email)->send(new ReminderMail($r, $text, self::reminderPdf($r), $company->legal_name ?: (string) $company->trade_name));
                    $done['email'] = now()->toISOString();
                } catch (\Throwable $e) {
                    $errors[] = 'Email not sent: '.$e->getMessage();
                }
            } elseif ($ch === 'sms') {
                $url = (string) $company->sms_gateway_url;
                if ($url === '') {
                    $errors[] = 'SMS gateway not configured (Localisation).';
                    continue;
                }
                if (! $c->phone) {
                    $errors[] = 'No phone number for this customer.';
                    continue;
                }
                $message = sprintf('%s: %s TND impaye(s) depuis %d jours. Merci de regulariser.',
                    $company->trade_name ?: $company->legal_name, number_format((float) $r->amount_overdue, 3, '.', ''), $r->oldest_days);
                try {
                    $res = Http::timeout(15)->get(str_replace(['{to}', '{message}'], [rawurlencode($c->phone), rawurlencode($message)], $url));
                    if ($res->successful()) {
                        $done['sms'] = now()->toISOString();
                    } else {
                        $errors[] = 'SMS gateway answered '.$res->status().'.';
                    }
                } catch (\Throwable $e) {
                    $errors[] = 'SMS not sent: '.$e->getMessage();
                }
            } elseif ($ch === 'letter') {
                $done['letter'] = now()->toISOString();
            }
        }
        $r->update(['channels' => $done]);
        if ($errors) {
            throw new InvalidTransition(implode(' ', $errors));
        }

        return $r->refresh();
    }

    // ======================================================= doubtful customers

    /**
     * Classify a customer as doubtful: their open balance moves to 416 and,
     * optionally, a provision is booked for part of it.
     *   Dr 416 / Cr 411 (balance);  Dr 6817 / Cr 491 (provision)
     */
    public static function markDoubtful(Customer $c, float $provisionPercent, User $user): Customer
    {
        if ($c->is_doubtful) {
            throw new InvalidTransition('This customer is already doubtful.');
        }
        $balance = self::r(array_sum(array_column(CustomerCreditService::openItems($c), 'open')));
        if ($balance <= 0) {
            throw new InvalidTransition('This customer owes nothing.');
        }
        $provision = self::r($balance * max(0, min(100, $provisionPercent)) / 100);

        return DB::transaction(function () use ($c, $user, $balance, $provision) {
            AccountingService::post(lines: [
                ['account' => AccountMap::code('doubtful_receivable'), 'debit' => $balance, 'label' => "Client douteux {$c->name}"],
                ['account' => AccountMap::code('receivable'), 'credit' => $balance, 'label' => "Client douteux {$c->name}"],
            ], user: $user, memo: "Reclassement en clients douteux — {$c->name}", referenceType: 'customer', referenceId: $c->id, journalCode: Journal::MISC);
            if ($provision > 0) {
                self::postProvision($c, $provision, $user);
            }
            $c->update(['is_doubtful' => true, 'doubtful_at' => now()->toDateString(), 'doubtful_amount' => $balance, 'provision_amount' => $provision]);

            return $c->refresh();
        });
    }

    /** Change the provision to a new total (dotation or reprise). */
    public static function setProvision(Customer $c, float $amount, User $user): Customer
    {
        if (! $c->is_doubtful) {
            throw new InvalidTransition('Only a doubtful customer has a provision.');
        }
        $diff = self::r($amount - (float) $c->provision_amount);
        if (abs($diff) > 0.0005) {
            DB::transaction(fn () => self::postProvision($c, $diff, $user));
            $c->update(['provision_amount' => self::r($amount)]);
        }

        return $c->refresh();
    }

    private static function postProvision(Customer $c, float $diff, User $user): void
    {
        $label = "Provision client {$c->name}";
        $lines = $diff > 0
            ? [['account' => AccountMap::code('provision_expense'), 'debit' => $diff, 'label' => $label],
                ['account' => AccountMap::code('provision_doubtful'), 'credit' => $diff, 'label' => $label]]
            : [['account' => AccountMap::code('provision_doubtful'), 'debit' => -$diff, 'label' => $label],
                ['account' => AccountMap::code('provision_reversal'), 'credit' => -$diff, 'label' => $label]];
        AccountingService::post(lines: $lines, user: $user, memo: $label, referenceType: 'customer', referenceId: $c->id, journalCode: Journal::MISC);
    }

    /**
     * Write off an irrecoverable amount: Dr 654 / Cr 416, and release the
     * matching share of the provision (Dr 491 / Cr 7817).
     */
    /**
     * Write a doubtful debt off. With `$vatJustification` (judgment, PV de
     * carence…), the TVA contained in the debt is recovered: the loss is booked
     * HT and the TVA goes back to TVA déductible, for the next declaration
     * (régularisation). The TVA share is that of the customer's unpaid invoices.
     */
    public static function writeOff(Customer $c, float $amount, User $user, ?string $vatJustification = null): Customer
    {
        if (! $c->is_doubtful) {
            throw new InvalidTransition('Classify the customer as doubtful before writing off.');
        }
        $balance = self::r(array_sum(array_column(CustomerCreditService::openItems($c), 'open')));
        $amount = self::r(min($amount, $balance));
        if ($amount <= 0) {
            throw new InvalidTransition('Nothing to write off.');
        }

        $vat = 0.0;
        if ($vatJustification !== null && trim($vatJustification) !== '') {
            TaxDeclarationService::assertOpen(now()->toDateString(), 'a TVA regularisation');
            $vat = self::r($amount * self::vatShare($c));
        }

        return DB::transaction(function () use ($c, $user, $amount, $vat, $vatJustification) {
            $label = "Créance irrécouvrable {$c->name}";
            $lines = [
                ['account' => AccountMap::code('bad_debt_expense'), 'debit' => self::r($amount - $vat), 'label' => $label],
                ['account' => AccountMap::code('doubtful_receivable'), 'credit' => $amount, 'label' => $label],
            ];
            if ($vat > 0) {
                $lines[] = ['account' => AccountMap::code('vat_deductible'), 'debit' => $vat, 'label' => "Régularisation TVA — {$label}"];
            }
            $entry = AccountingService::post(lines: $lines, user: $user, memo: "Passage en perte — {$c->name}", referenceType: 'customer', referenceId: $c->id, journalCode: Journal::MISC);
            if ($vat > 0) {
                DB::table('vat_adjustments')->insert([
                    'adjustment_date' => now()->toDateString(), 'customer_id' => $c->id, 'reason' => 'bad_debt',
                    'justification' => mb_substr(trim($vatJustification), 0, 255), 'base_ttc' => $amount, 'vat_amount' => $vat,
                    'journal_entry_id' => $entry->id, 'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $release = self::r(min((float) $c->provision_amount, $amount));
            if ($release > 0) {
                self::postProvision($c, -$release, $user);
            }
            $c->update([
                'written_off_amount' => self::r((float) $c->written_off_amount + $amount),
                'provision_amount' => self::r((float) $c->provision_amount - $release),
            ]);

            return $c->refresh();
        });
    }

    /** Share of TVA in the customer's unpaid invoices (TVA / TTC). */
    public static function vatShare(Customer $c): float
    {
        $open = collect(CustomerCreditService::openItems($c))->where('type', 'invoice')->pluck('id');
        $sales = \App\Models\Sale::with('lines')->whereIn('id', $open)->get();
        $gross = (float) $sales->sum(fn ($s) => $s->lines->sum(fn ($l) => $l->subtotal()));

        return $gross > 0 ? (float) $sales->sum(fn ($s) => $s->lines->sum(fn ($l) => $l->vatAmount())) / $gross : 0.0;
    }

    // ======================================================== bounced cheques

    /** Start the legal follow-up when a cheque bounces (Loi 2024-41). */
    public static function startFollowup(PaymentInstrument $i): void
    {
        if ($i->kind !== PaymentInstrument::KIND_CHEQUE || ! $i->isIncoming()) {
            return;
        }
        $days = (int) (CompanyProfile::current()->cheque_cnp_working_days ?: 7);
        $d = Carbon::parse($i->bounced_at ?? now());
        $added = 0;
        while ($added < $days) {
            $d->addDay();
            if (HolidayService::isBusinessDay($d)) {
                $added++;
            }
        }
        $i->update(['followup_status' => 'notice', 'cnp_expected_at' => $d->toDateString()]);
    }

    /** Record a step: cnp (certificat de non-paiement), complaint, regularised, written_off. */
    public static function followupStep(PaymentInstrument $i, string $step, string $date, string $notes = ''): PaymentInstrument
    {
        if ($i->status !== PaymentInstrument::STATUS_BOUNCED && $step !== 'regularised') {
            throw new InvalidTransition('Only a bounced instrument has a follow-up.');
        }
        $notesAll = trim(($i->followup_notes ?? '')."\n".Carbon::parse($date)->format('d/m/Y')." — {$step}".($notes !== '' ? ": {$notes}" : ''));
        $update = ['followup_status' => $step, 'followup_notes' => $notesAll];
        if ($step === 'cnp') {
            $update['cnp_received_at'] = $date;
            $update['regularisation_deadline'] = Carbon::parse($date)->addMonthsNoOverflow((int) (CompanyProfile::current()->cheque_regularisation_months ?: 9))->toDateString();
        } elseif ($step === 'complaint') {
            $update['complaint_filed_at'] = $date;
        }
        $i->update($update);

        return $i->refresh();
    }
}
