<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\BankAccount;
use App\Models\CompanyProfile;
use App\Models\Journal;
use App\Models\Payment;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Sale;
use App\Models\TaxDeclaration;
use App\Models\User;
use App\Models\WithholdingRate;
use App\Support\AccountMap;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Déclaration mensuelle des impôts — built from the books, section by
 * section as on the DGI form (imprimé 2023):
 *
 *   retenues à la source (salaries from payroll + supplier payments, by line
 *   of the form) · TFP · FOPROLOS · droit de consommation (manual) · TVA ·
 *   autres taxes sur le CA (FODEC) · droit de timbre · TCL · summary.
 *
 * Lifecycle: draft (recomputed at will) → locked (figures frozen, the month is
 * closed to changes) → filed (deposited) → paid (receipt from the recette des
 * finances, payment posted). A locked month is corrected in a later month
 * (régularisation), never by editing it.
 */
class TaxDeclarationService
{
    /** Form lines for payroll withholdings. */
    private const LINE_SALARIES = '1';
    private const LINE_CSS = '3';

    // ---------------------------------------------------------------- compute

    public static function compute(string $period, array $adjustments = []): array
    {
        $from = "{$period}-01";
        $to = Carbon::parse($from)->endOfMonth()->toDateString();
        $profile = CompanyProfile::current();
        $r = fn ($n) => round((float) $n, Money::SCALE);

        // --- 1. Retenues à la source -------------------------------------
        $slips = Payslip::whereIn('payroll_run_id', PayrollRun::query()
            ->whereIn('status', [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID])
            ->whereBetween('period_month', [$from, $to])->select('id'))->get();
        $grossSalaries = $r($slips->sum('gross_pay'));
        $taxable = $r($slips->sum('taxable_base'));

        $rsLines = [];
        if ((float) $slips->sum('irpp') > 0) {
            $rsLines[] = ['line' => self::LINE_SALARIES, 'label' => 'Traitements, salaires, pensions et rentes viagères (droit commun)',
                'base' => $taxable, 'rate' => null, 'amount' => $r($slips->sum('irpp')), 'source' => 'payroll'];
        }
        if ((float) $slips->sum('css') > 0) {
            $rsLines[] = ['line' => self::LINE_CSS, 'label' => 'Contribution sociale de solidarité due sur les salaires',
                'base' => $taxable, 'rate' => null, 'amount' => $r($slips->sum('css')), 'source' => 'payroll'];
        }

        $rates = WithholdingRate::all()->keyBy('code');
        $payments = Payment::where('direction', Payment::DIRECTION_OUT)
            ->where('withholding_amount', '>', 0)
            ->whereBetween('payment_date', [$from, $to])->get();
        $groups = [];
        foreach ($payments as $p) {
            $rate = $rates[$p->withholding_code] ?? null;
            $line = $rate?->declaration_line ?: '—';
            $key = $line.'|'.(float) $p->withholding_rate;
            $groups[$key] ??= ['line' => $line, 'label' => $rate?->label ?? 'Autres retenues', 'base' => 0.0,
                'rate' => (float) $p->withholding_rate, 'amount' => 0.0, 'source' => 'payments', 'count' => 0];
            $groups[$key]['base'] += (float) $p->amount + (float) $p->withholding_amount;
            $groups[$key]['amount'] += (float) $p->withholding_amount;
            $groups[$key]['count']++;
        }
        foreach ($groups as $g) {
            $g['base'] = $r($g['base']);
            $g['amount'] = $r($g['amount']);
            $rsLines[] = $g;
        }
        usort($rsLines, fn ($a, $b) => (int) $a['line'] <=> (int) $b['line']);
        $rsTotal = $r(array_sum(array_column($rsLines, 'amount')));
        $rsPayroll = $r(array_sum(array_map(fn ($l) => $l['source'] === 'payroll' ? $l['amount'] : 0, $rsLines)));

        // --- 2. TFP and FOPROLOS (on gross salaries) ----------------------
        $tfp = ['base' => $grossSalaries, 'rate' => (float) $profile->tfp_rate, 'amount' => $r($grossSalaries * (float) $profile->tfp_rate / 100)];
        $foprolos = ['base' => $grossSalaries, 'rate' => (float) $profile->foprolos_rate, 'amount' => $r($grossSalaries * (float) $profile->foprolos_rate / 100)];

        // --- 3. TVA -------------------------------------------------------
        $v = VatService::forPeriod($from, $to);
        $carried = VatService::creditBefore($from);
        $turnover = VatService::mergeRates([[$v['sales']['by_rate'], 1], [$v['pos']['by_rate'], 1]]);
        $collected = $r($v['sales']['vat'] + $v['pos']['vat']);                   // (I)
        // (II): purchases, credit notes, TVA withheld by public customers, TVA recovered on bad debts.
        $deductible = $r($v['bills']['vat'] + $v['imports']['vat'] + $v['financing']['vat'] + $v['credit_notes']['vat'] + $v['vat_withheld'] + $v['vat_adjustments']);
        $balance = $r($collected - $deductible - $carried);
        $vat = [
            'turnover_by_rate' => $turnover,                       // 1 — CA soumis HT, par taux
            'purchases_by_rate' => $v['bills']['by_rate'],         // 2 — autres achats locaux
            'credit_notes_vat' => $r($v['credit_notes']['vat']),   // 4 — déduction complémentaire (annulations)
            'vat_withheld' => $v['vat_withheld'],                  // TVA retenue à la source par les organismes publics
            'imports' => $v['imports'],                            // TVA paid at customs
            'financing' => $v['financing'],                        // TVA on leasing rents and bank commissions
            'vat_adjustments' => $v['vat_adjustments'],            // régularisation sur créances irrécouvrables
            'suspension' => $v['suspension'],                      // CA en suspension de TVA (art. 11)
            'exempt' => $v['exempt'],                              // CA exonéré
            'collected' => $collected,
            'deductible' => $deductible,
            'credit_carried' => $carried,                          // crédit du mois précédent
            'due' => max(0.0, $balance),
            'credit_out' => max(0.0, -$balance),
            'pending_bills_vat' => $r($v['pending_bills']['vat']),
            'unbilled_receipts_vat' => $r($v['unbilled_receipts']['vat']),
        ];

        // Turnover in the period, net of credit notes.
        $turnoverTtc = $r($v['sales']['gross'] + $v['pos']['gross'] - $v['credit_notes']['gross']);
        $turnoverHt = $r($turnoverTtc - ($v['sales']['vat'] + $v['pos']['vat'] - $v['credit_notes']['vat']));

        // --- 4. Autres taxes sur le CA: FODEC, as invoiced on the products subject to it --
        $fodec = [
            'base' => $r($v['sales']['fodec']['base'] + $v['pos']['fodec']['base'] - $v['credit_notes']['fodec']['base']),
            'rate' => (float) $profile->fodec_rate,
            'amount' => $r($v['sales']['fodec']['amount'] + $v['pos']['fodec']['amount'] - $v['credit_notes']['fodec']['amount']),
        ];

        // --- 5. Droit de consommation: as invoiced per product, plus any amount typed in --
        $dutyInvoiced = $r($v['sales']['duty']['amount'] + $v['pos']['duty']['amount'] - $v['credit_notes']['duty']['amount']);
        $dutyManual = $r($adjustments['consumption_duty'] ?? 0);
        $consumption = $r($dutyInvoiced + $dutyManual);

        // --- 6. Droit de timbre on invoices -------------------------------
        $stamped = Sale::where('status', Sale::STATUS_CONFIRMED)->whereBetween('sale_date', [$from, $to])
            ->where('stamp_duty', '>', 0)->get(['stamp_duty']);
        $stamp = ['documents' => $stamped->count(), 'amount' => $r($stamped->sum('stamp_duty'))];

        // --- 7. TCL (collectivités locales): % of local gross turnover -----
        $tcl = ['base' => $turnoverTtc, 'rate' => (float) $profile->tcl_rate, 'amount' => $r(max(0, $turnoverTtc) * (float) $profile->tcl_rate / 100)];

        // --- Summary -------------------------------------------------------
        $penalties = $r($adjustments['penalties'] ?? 0);
        $summary = [
            ['key' => 'withholding', 'label' => 'Retenues à la source', 'amount' => $rsTotal],
            ['key' => 'tfp', 'label' => 'Taxe de formation professionnelle', 'amount' => $tfp['amount']],
            ['key' => 'foprolos', 'label' => 'FOPROLOS', 'amount' => $foprolos['amount']],
            ['key' => 'consumption', 'label' => 'Droit de consommation', 'amount' => $consumption],
            ['key' => 'vat', 'label' => 'Taxe sur la valeur ajoutée', 'amount' => $vat['due']],
            ['key' => 'other_turnover', 'label' => "Autres taxes sur le chiffre d'affaires (FODEC)", 'amount' => $fodec['amount']],
            ['key' => 'stamp', 'label' => 'Droit de timbre', 'amount' => $stamp['amount']],
            ['key' => 'tcl', 'label' => 'TCL — taxe sur les établissements', 'amount' => $tcl['amount']],
        ];
        $principal = $r(array_sum(array_column($summary, 'amount')));

        return [
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'company' => [
                'name' => $profile->legal_name ?: $profile->trade_name,
                'tax_id' => $profile->tax_id, 'vat_code' => $profile->vat_code,
                'category_code' => $profile->category_code, 'establishment_code' => $profile->establishment_code,
                'full_tax_id' => $profile->fullTaxId(),
                'address' => trim(($profile->address ?? '').' '.($profile->city ?? '')),
                'postal_code' => $profile->postal_code, 'activity' => $profile->activity,
            ],
            'withholding' => ['lines' => $rsLines, 'total' => $rsTotal, 'payroll' => $rsPayroll, 'suppliers' => $r($rsTotal - $rsPayroll)],
            'tfp' => $tfp,
            'foprolos' => $foprolos,
            'consumption' => ['amount' => $consumption, 'invoiced' => $dutyInvoiced, 'manual' => $dutyManual,
                'base' => $r($v['sales']['duty']['base'] + $v['pos']['duty']['base'] - $v['credit_notes']['duty']['base'])],
            'vat' => $vat,
            'other_turnover' => ['fodec' => $fodec],
            'stamp' => $stamp,
            'tcl' => $tcl,
            'summary' => $summary,
            'penalties' => $penalties,
            'principal' => $principal,
            'total' => $r($principal + $penalties),
            'computed_at' => now()->toISOString(),
        ];
    }

    // -------------------------------------------------------------- lifecycle

    public static function dueDate(string $period): Carbon
    {
        $next = Carbon::parse("{$period}-01")->addMonthNoOverflow();
        $day = min((int) (CompanyProfile::current()->declaration_due_day ?: 28), $next->daysInMonth);

        // A deadline on a weekend moves to the next working day.
        return FiscalCalendarService::workingDay($next->setDay($day));
    }

    public static function create(string $period, User $user, string $kind = TaxDeclaration::KIND_SPONTANEOUS): TaxDeclaration
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw new InvalidTransition('The period must be a month (YYYY-MM).');
        }
        if (Carbon::parse("{$period}-01")->gt(now()->startOfMonth())) {
            throw new InvalidTransition('A month can only be declared once it has started.');
        }
        $existing = TaxDeclaration::where('period', $period)->where('kind', TaxDeclaration::KIND_SPONTANEOUS)->first();
        if ($kind === TaxDeclaration::KIND_SPONTANEOUS && $existing) {
            throw new InvalidTransition("{$period} already has a declaration ({$existing->status}).");
        }
        if ($kind === TaxDeclaration::KIND_CORRECTIVE && ! ($existing && in_array($existing->status, TaxDeclaration::DECLARED, true))) {
            throw new InvalidTransition('A corrective declaration needs an already declared month.');
        }

        $data = self::compute($period);

        return TaxDeclaration::create([
            'period' => $period,
            'kind' => $kind,
            'data' => $data,
            'adjustments' => [],
            'total_due' => $data['total'],
            'vat_credit_out' => $data['vat']['credit_out'],
            'due_date' => self::dueDate($period)->toDateString(),
            'recette_name' => CompanyProfile::current()->recette_name ?? '',
            'recette_code' => CompanyProfile::current()->recette_code ?? '',
            'created_by' => $user->id,
        ]);
    }

    /** Recompute a draft from the books (and its manual adjustments). */
    public static function refresh(TaxDeclaration $d, ?array $adjustments = null): TaxDeclaration
    {
        if ($d->status !== TaxDeclaration::STATUS_DRAFT) {
            throw new InvalidTransition('Only a draft declaration can be recomputed.');
        }
        $adj = $adjustments ?? ($d->adjustments ?? []);
        $data = self::compute($d->period, $adj);
        $d->update(['data' => $data, 'adjustments' => $adj, 'total_due' => $data['total'], 'vat_credit_out' => $data['vat']['credit_out']]);

        return $d->refresh();
    }

    /** Freeze the figures and close the month to changes. */
    public static function lock(TaxDeclaration $d, User $user): TaxDeclaration
    {
        if ($d->status !== TaxDeclaration::STATUS_DRAFT) {
            throw new InvalidTransition('Only a draft declaration can be locked.');
        }
        self::refresh($d);   // lock exactly what the books say now

        return DB::transaction(function () use ($d, $user) {
            $entry = self::postVatLiquidation($d->refresh(), $user);
            $d->update(['status' => TaxDeclaration::STATUS_LOCKED, 'locked_at' => now(), 'locked_by' => $user->id,
                'liquidation_entry_id' => $entry?->id]);

            return $d->refresh();
        });
    }

    /** Reopen a locked (not yet filed) month. */
    public static function unlock(TaxDeclaration $d, User $user): TaxDeclaration
    {
        if ($d->status !== TaxDeclaration::STATUS_LOCKED) {
            throw new InvalidTransition('Only a locked, not yet filed, declaration can be reopened.');
        }
        return DB::transaction(function () use ($d, $user) {
            // Undo the TVA liquidation with a mirror entry (the ledger stays append-only).
            if ($d->liquidation_entry_id && ($orig = \App\Models\JournalEntry::with('lines')->find($d->liquidation_entry_id))) {
                AccountingService::post(
                    lines: $orig->lines->map(fn ($l) => ['account' => (int) $l->account_id, 'debit' => (float) $l->credit,
                        'credit' => (float) $l->debit, 'label' => "Annulation liquidation TVA {$d->period}"])->all(),
                    user: $user,
                    memo: "Réouverture de la déclaration {$d->period}",
                    referenceType: 'tax_declaration',
                    referenceId: $d->id,
                    journalCode: Journal::MISC,
                );
            }
            $d->update(['status' => TaxDeclaration::STATUS_DRAFT, 'locked_at' => null, 'locked_by' => null, 'liquidation_entry_id' => null]);

            return $d->refresh();
        });
    }

    public static function file(TaxDeclaration $d, string $filedAt, string $reference = ''): TaxDeclaration
    {
        if ($d->status !== TaxDeclaration::STATUS_LOCKED) {
            throw new InvalidTransition('Lock the declaration before filing it.');
        }
        $d->update(['status' => TaxDeclaration::STATUS_FILED, 'filed_at' => $filedAt, 'filing_reference' => $reference]);

        return $d->refresh();
    }

    /**
     * Record the payment made at the recette des finances and post it:
     *   Dr each tax liability (or the taxes expense) / Cr treasury.
     */
    public static function pay(TaxDeclaration $d, array $data, User $user): TaxDeclaration
    {
        if (! in_array($d->status, [TaxDeclaration::STATUS_LOCKED, TaxDeclaration::STATUS_FILED], true)) {
            throw new InvalidTransition('Lock the declaration before paying it.');
        }
        $total = round((float) $d->total_due, Money::SCALE);
        if ($total <= 0) {
            throw new InvalidTransition('Nothing to pay this month (TVA credit carried forward).');
        }
        $method = $data['payment_method'];
        if ($method === Payment::METHOD_TRANSFER && empty($data['bank_account_id'])) {
            throw new InvalidTransition('A bank transfer needs a bank account.');
        }

        return DB::transaction(function () use ($d, $data, $user, $total, $method) {
            $s = collect($d->data['summary'] ?? [])->keyBy('key');
            $amount = fn ($k) => round((float) ($s[$k]['amount'] ?? 0), Money::SCALE);
            $label = "Déclaration mensuelle {$d->period}";

            $payroll = round((float) ($d->data['withholding']['payroll'] ?? 0), Money::SCALE);
            $debits = [
                'withholding_payable' => round($amount('withholding') - $payroll, Money::SCALE),
                'income_tax_payable' => $payroll,
                'vat_payable' => $amount('vat'),
                'stamp_duty' => $amount('stamp'),
                // TFP and FOPROLOS were accrued when payroll was approved.
                'payroll_taxes_payable' => round($amount('tfp') + $amount('foprolos'), Money::SCALE),
                // FODEC and droit de consommation invoiced to customers were collected on 4371 / 4372;
                // a droit de consommation typed in by hand and the TCL are a cost.
                'fodec_payable' => $amount('other_turnover'),
                'consumption_duty_payable' => round((float) ($d->data['consumption']['invoiced'] ?? 0), Money::SCALE),
                'taxes_expense' => round($amount('consumption') - (float) ($d->data['consumption']['invoiced'] ?? 0) + $amount('tcl'), Money::SCALE),
                'tax_penalties' => round((float) ($d->data['penalties'] ?? 0), Money::SCALE),
            ];

            $lines = [];
            foreach ($debits as $key => $value) {
                if ($value > 0) {
                    $lines[] = ['account' => AccountMap::code($key), 'debit' => $value, 'label' => $label];
                }
            }
            $treasury = $method === Payment::METHOD_CASH
                ? AccountMap::code('cash')
                : (BankAccount::find($data['bank_account_id'] ?? 0)?->glAccount?->code ?? AccountMap::code('bank'));
            $lines[] = ['account' => $treasury, 'credit' => $total, 'label' => $label];

            $entry = AccountingService::post(
                lines: $lines,
                user: $user,
                memo: $label.($data['receipt_number'] ? " — quittance {$data['receipt_number']}" : ''),
                referenceType: 'tax_declaration',
                referenceId: $d->id,
                date: $data['paid_at'],
                journalCode: $method === Payment::METHOD_CASH ? Journal::CASH : Journal::BANK,
            );

            $d->update([
                'status' => TaxDeclaration::STATUS_PAID,
                'filed_at' => $d->filed_at ?? $data['paid_at'],   // paid at the recette = filed there too
                'paid_at' => $data['paid_at'],
                'paid_amount' => $total,
                'receipt_number' => $data['receipt_number'] ?? '',
                'recette_name' => $data['recette_name'] ?? $d->recette_name,
                'recette_code' => $data['recette_code'] ?? $d->recette_code,
                'payment_method' => $method,
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'payment_entry_id' => $entry->id,
            ]);

            return $d->refresh();
        });
    }

    /**
     * TVA liquidation of the month, posted when it is locked:
     *   Dr TVA collectée (sales + POS − avoirs)
     *     / Cr TVA déductible (what it absorbs, incl. the credit carried)
     *     / Cr TVA à payer (the amount due)
     * What stays on TVA déductible is the credit carried forward.
     */
    private static function postVatLiquidation(TaxDeclaration $d, User $user): ?\App\Models\JournalEntry
    {
        $v = $d->data['vat'] ?? [];
        $collected = round((float) ($v['collected'] ?? 0) - (float) ($v['credit_notes_vat'] ?? 0), Money::SCALE);
        if ($collected <= 0) {
            return null;
        }
        $due = round((float) ($v['due'] ?? 0), Money::SCALE);
        $absorbed = round($collected - $due, Money::SCALE);
        $label = "Liquidation TVA {$d->period}";
        $lines = [['account' => AccountMap::code('vat_collected'), 'debit' => $collected, 'label' => $label]];
        if ($absorbed > 0) {
            $lines[] = ['account' => AccountMap::code('vat_deductible'), 'credit' => $absorbed, 'label' => $label];
        }
        if ($due > 0) {
            $lines[] = ['account' => AccountMap::code('vat_payable'), 'credit' => $due, 'label' => $label];
        }

        return AccountingService::post(
            lines: $lines,
            user: $user,
            memo: $label,
            referenceType: 'tax_declaration',
            referenceId: $d->id,
            date: Carbon::parse("{$d->period}-01")->endOfMonth()->toDateString(),
            journalCode: Journal::MISC,
        );
    }

    // ------------------------------------------------------------ period lock

    /** True when the month containing $date has a locked, filed or paid declaration. */
    public static function isLocked(string $date): bool
    {
        return TaxDeclaration::where('period', substr($date, 0, 7))
            ->whereIn('status', TaxDeclaration::DECLARED)->exists();
    }

    /** Refuse a change dated in a declared month. */
    public static function assertOpen(?string $date, string $what): void
    {
        $date = $date ?: now()->toDateString();
        if (self::isLocked($date)) {
            $month = substr($date, 0, 7);
            throw new InvalidTransition(
                "{$month} is already declared to the tax office: {$what} dated in that month can no longer change. "
                .'Record it in the current month instead (régularisation).'
            );
        }
    }
}
