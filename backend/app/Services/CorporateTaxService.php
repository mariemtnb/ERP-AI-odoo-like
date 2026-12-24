<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\BankAccount;
use App\Models\CompanyProfile;
use App\Models\CorporateTaxReturn;
use App\Models\FiscalObligation;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\ProvisionalInstallment;
use App\Models\User;
use App\Support\AccountMap;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Impôt sur les sociétés.
 *
 *  Accounting result (ledger, calendar year)
 *  + add-backs (IS/CSS and tax penalties booked as expenses — not deductible —
 *    plus any typed in) − deductions (typed in)
 *  = taxable result (rounded down to the dinar, never below 0)
 *  × IS rate = IS; tax due = max(IS, minimum d'impôt on local turnover TTC);
 *  CSS = max(minimum, taxable × rate).
 *
 *  Liquidation: tax due − acomptes paid in the year − retenues suffered in the
 *  year = balance to pay (+ CSS) or credit carried forward.
 *
 *  Acomptes provisionnels for year N: 3 × 30 % of the tax due for N−1, due on
 *  the 'provisional_installment' deadlines; retenues suffered can be imputed
 *  on them.
 */
class CorporateTaxService
{
    private static function r(float $n): float
    {
        return round($n, Money::SCALE);
    }

    /** Balance (debit − credit) of a mapped account over a period. */
    private static function balance(string $key, string $from, string $to): float
    {
        $code = AccountMap::codeOrNull($key);
        if (! $code) {
            return 0.0;
        }

        return (float) DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('accounts.code', $code)
            ->whereBetween('journal_entries.entry_date', [$from, $to])
            ->sum(DB::raw('journal_entry_lines.debit - journal_entry_lines.credit'));
    }

    /** Retenues à la source suffered in a period: withheld by customers, or advanced at customs on imports. */
    public static function withholdingsSuffered(string $from, string $to): float
    {
        return self::r((float) Payment::where('direction', Payment::DIRECTION_IN)
            ->whereBetween('payment_date', [$from, $to])->sum('withholding_amount')
            + ImportFileService::incomeTaxAdvances($from, $to));
    }

    public static function compute(int $year, array $adjustments = []): array
    {
        $p = CompanyProfile::current();
        $from = "{$year}-01-01";
        $to = "{$year}-12-31";

        $is = AccountingService::incomeStatement($from, $to);
        $accounting = self::r((float) $is['net_profit']);

        // Automatic add-backs: the tax itself and tax penalties are not deductible.
        $auto = [];
        foreach ([['corporate_tax_expense', 'IS et CSS comptabilisés en charges'], ['tax_penalties', 'Pénalités fiscales']] as [$key, $label]) {
            $amount = self::r(self::balance($key, $from, $to));
            if ($amount > 0) {
                $auto[] = ['label' => $label, 'amount' => $amount, 'auto' => true];
            }
        }
        $addBacks = array_merge($auto, array_map(fn ($a) => ['label' => (string) $a['label'], 'amount' => self::r((float) $a['amount']), 'auto' => false],
            $adjustments['add_backs'] ?? []));
        $deductions = array_map(fn ($a) => ['label' => (string) $a['label'], 'amount' => self::r((float) $a['amount'])],
            $adjustments['deductions'] ?? []);

        $fiscalResult = self::r($accounting + array_sum(array_column($addBacks, 'amount')) - array_sum(array_column($deductions, 'amount')));
        $taxable = max(0.0, floor($fiscalResult));   // arrondi au dinar inférieur

        $rate = (float) $p->corporate_tax_rate;
        $corporateTax = self::r($taxable * $rate / 100);

        $turnover = (float) VatService::forPeriod($from, $to)['output_gross'];   // local turnover TTC
        $minimum = self::r(max((float) $p->minimum_tax_floor, max(0, $turnover) * (float) $p->minimum_tax_rate / 100));
        $taxDue = max($corporateTax, $minimum);
        $css = self::r(max((float) $p->css_company_minimum, $taxable * (float) $p->css_company_rate / 100));

        $installments = ProvisionalInstallment::where('fiscal_year', $year)->where('status', 'paid')->get();
        $installmentsCash = self::r((float) $installments->sum('paid_amount'));
        $withholdings = self::withholdingsSuffered($from, $to);
        $balance = self::r($taxDue - $installmentsCash - $withholdings);

        return [
            'fiscal_year' => $year,
            'from' => $from,
            'to' => $to,
            'total_income' => (float) $is['total_income'],
            'total_expenses' => (float) $is['total_expenses'],
            'accounting_result' => $accounting,
            'add_backs' => $addBacks,
            // Expenses paid in cash from the limit: deductible only once the 20 % fine is paid. Shown, not added.
            'cash_payments' => (function () use ($year) {
                $l = CashPaymentService::listing($year);

                return ['count' => count($l['suppliers']), 'amount' => $l['suppliers_total'], 'fine' => $l['fines_total']];
            })(),
            'deductions' => $deductions,
            'fiscal_result' => $fiscalResult,
            'taxable_result' => $taxable,
            'rate' => $rate,
            'corporate_tax' => $corporateTax,
            'turnover_ttc' => self::r($turnover),
            'minimum_tax' => $minimum,
            'minimum_applies' => $minimum > $corporateTax,
            'tax_due' => self::r($taxDue),
            'installments' => $installments->map(fn ($i) => ['number' => $i->number, 'paid_at' => $i->paid_at?->format('Y-m-d'), 'amount' => (float) $i->paid_amount])->values()->all(),
            'installments_paid' => $installmentsCash,
            'withholdings' => $withholdings,
            'balance' => $balance,
            'css' => $css,
            'to_pay' => self::r(max(0, $balance) + $css),
            'credit' => self::r(max(0, -$balance)),
            'computed_at' => now()->toISOString(),
        ];
    }

    /** Deadline of an obligation in a given month, from the fiscal calendar rules. */
    private static function deadline(string $code, int $year, int $month, int $fallbackDay): Carbon
    {
        $o = FiscalObligation::where('code', $code)->first();

        return $o ? FiscalCalendarService::dueDate($o, sprintf('%d-%02d', $year, $month))
            : FiscalCalendarService::workingDay(Carbon::create($year, $month, $fallbackDay));
    }

    // ---------------------------------------------------------------- return

    public static function create(int $year, User $user): CorporateTaxReturn
    {
        if ($year >= (int) now()->year) {
            throw new InvalidTransition("The {$year} return can only be prepared once the year is over.");
        }
        if (CorporateTaxReturn::where('fiscal_year', $year)->exists()) {
            throw new InvalidTransition("{$year} already has a return.");
        }
        $data = self::compute($year);

        return CorporateTaxReturn::create(self::figures($data) + [
            'fiscal_year' => $year,
            'data' => $data,
            'adjustments' => ['add_backs' => [], 'deductions' => []],
            'due_date' => self::deadline('annual_corporate_tax', $year + 1, 3, 25)->toDateString(),
            'created_by' => $user->id,
        ]);
    }

    private static function figures(array $data): array
    {
        return ['tax_due' => $data['tax_due'], 'css' => $data['css'], 'to_pay' => $data['to_pay'], 'credit' => $data['credit']];
    }

    public static function refresh(CorporateTaxReturn $r, ?array $adjustments = null): CorporateTaxReturn
    {
        if ($r->status !== CorporateTaxReturn::STATUS_DRAFT) {
            throw new InvalidTransition('Only a draft return can be recomputed.');
        }
        $adj = $adjustments ?? ($r->adjustments ?? []);
        $data = self::compute((int) $r->fiscal_year, $adj);
        $r->update(self::figures($data) + ['data' => $data, 'adjustments' => $adj]);

        return $r->refresh();
    }

    /** Freeze the figures and book the tax of the year: Dr IS expense / Cr IS payable. */
    public static function lock(CorporateTaxReturn $r, User $user): CorporateTaxReturn
    {
        self::refresh($r);

        return DB::transaction(function () use ($r, $user) {
            $amount = self::r((float) $r->tax_due + (float) $r->css);
            $entry = $amount > 0 ? AccountingService::post(
                lines: [
                    ['account' => AccountMap::code('corporate_tax_expense'), 'debit' => $amount, 'label' => "IS et CSS {$r->fiscal_year}"],
                    ['account' => AccountMap::code('corporate_tax_payable'), 'credit' => $amount, 'label' => "IS et CSS {$r->fiscal_year}"],
                ],
                user: $user,
                memo: "Impôt sur les sociétés {$r->fiscal_year}",
                referenceType: 'corporate_tax',
                referenceId: $r->id,
                date: "{$r->fiscal_year}-12-31",
                journalCode: Journal::MISC,
            ) : null;
            $r->update(['status' => CorporateTaxReturn::STATUS_LOCKED, 'provision_entry_id' => $entry?->id]);

            return $r->refresh();
        });
    }

    public static function file(CorporateTaxReturn $r, string $filedAt): CorporateTaxReturn
    {
        if ($r->status !== CorporateTaxReturn::STATUS_LOCKED) {
            throw new InvalidTransition('Lock the return before filing it.');
        }
        $r->update(['status' => CorporateTaxReturn::STATUS_FILED, 'filed_at' => $filedAt]);

        return $r->refresh();
    }

    /**
     * Settle the year: the acomptes and retenues are imputed on the tax, the
     * rest (and the CSS) is paid.
     *   Dr IS payable (tax due + CSS)
     *     / Cr acomptes versés / Cr retenues subies (up to the tax due)
     *     / Cr treasury (what is left to pay)
     * Whatever acomptes/retenues exceed the tax stays on their accounts: the
     * credit carried forward.
     */
    public static function pay(CorporateTaxReturn $r, array $data, User $user): CorporateTaxReturn
    {
        if (! in_array($r->status, [CorporateTaxReturn::STATUS_LOCKED, CorporateTaxReturn::STATUS_FILED], true)) {
            throw new InvalidTransition('Lock the return before settling it.');
        }

        return DB::transaction(function () use ($r, $data, $user) {
            $d = $r->data;
            $taxDue = (float) $d['tax_due'];
            $used = min($taxDue, (float) $d['installments_paid'] + (float) $d['withholdings']);
            $fromInstallments = self::r(min((float) $d['installments_paid'], $used));
            $fromWithholdings = self::r($used - $fromInstallments);
            $cash = self::r((float) $r->to_pay);
            $label = "Liquidation IS {$r->fiscal_year}";

            $lines = [['account' => AccountMap::code('corporate_tax_payable'), 'debit' => self::r($taxDue + (float) $r->css), 'label' => $label]];
            if ($fromInstallments > 0) {
                $lines[] = ['account' => AccountMap::code('provisional_tax'), 'credit' => $fromInstallments, 'label' => $label];
            }
            if ($fromWithholdings > 0) {
                $lines[] = ['account' => AccountMap::code('withholding_receivable'), 'credit' => $fromWithholdings, 'label' => $label];
            }
            if ($cash > 0) {
                $lines[] = ['account' => self::treasury($data), 'credit' => $cash, 'label' => $label];
            }
            $entry = count($lines) > 1 ? AccountingService::post(
                lines: $lines, user: $user, memo: $label.($data['receipt_number'] ?? '' ? " — quittance {$data['receipt_number']}" : ''),
                referenceType: 'corporate_tax', referenceId: $r->id, date: $data['paid_at'],
                journalCode: ($data['payment_method'] ?? '') === Payment::METHOD_CASH ? Journal::CASH : Journal::BANK,
            ) : null;

            $r->update([
                'status' => CorporateTaxReturn::STATUS_PAID,
                'filed_at' => $r->filed_at ?? $data['paid_at'],
                'paid_at' => $data['paid_at'],
                'receipt_number' => $data['receipt_number'] ?? '',
                'payment_method' => $data['payment_method'] ?? '',
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'payment_entry_id' => $entry?->id,
            ]);
            self::markCalendar('annual_corporate_tax', sprintf('%d-03', $r->fiscal_year + 1), $data, $cash, $user);

            return $r->refresh();
        });
    }

    // ------------------------------------------------------------ acomptes

    /**
     * Create the 3 acomptes of `$year`. The base is the tax due of the
     * previous year's return; without one in the ERP, pass `$baseTax`.
     */
    public static function generateInstallments(int $year, ?float $baseTax = null): array
    {
        if (ProvisionalInstallment::where('fiscal_year', $year)->exists()) {
            throw new InvalidTransition("The {$year} acomptes already exist.");
        }
        $previous = CorporateTaxReturn::where('fiscal_year', $year - 1)->whereIn('status', CorporateTaxReturn::FINAL)->first();
        $base = $baseTax ?? ($previous ? (float) $previous->tax_due : null);
        if ($base === null) {
            throw new InvalidTransition('No locked '.($year - 1).' return in the ERP: give last year\'s tax (base_tax).');
        }

        $p = CompanyProfile::current();
        $rate = (float) $p->provisional_installment_rate;
        $o = FiscalObligation::where('code', 'provisional_installment')->first();
        $months = $o ? array_map('intval', $o->months) : [6, 9, 12];
        sort($months);

        $rows = [];
        foreach (array_slice($months, 0, 3) as $i => $month) {
            $rows[] = ProvisionalInstallment::create([
                'fiscal_year' => $year,
                'number' => $i + 1,
                'base_year' => $year - 1,
                'base_tax' => self::r($base),
                'rate' => $rate,
                'amount' => self::r($base * $rate / 100),
                'due_date' => self::deadline('provisional_installment', $year, $month, 28)->toDateString(),
            ]);
        }

        return $rows;
    }

    /** Retenues suffered this year that no acompte has absorbed yet. */
    public static function withholdingsAvailable(int $year, string $until): float
    {
        $suffered = self::withholdingsSuffered("{$year}-01-01", $until);
        $imputed = (float) ProvisionalInstallment::where('fiscal_year', $year)->sum('withholdings_imputed');

        return self::r(max(0, $suffered - $imputed));
    }

    /**
     * Pay an acompte: Dr acomptes versés (cash) / Cr treasury. Retenues
     * suffered can be imputed on it (they stay on their own account until the
     * annual liquidation).
     */
    public static function payInstallment(ProvisionalInstallment $i, array $data, User $user): ProvisionalInstallment
    {
        if ($i->status === 'paid') {
            throw new InvalidTransition('This acompte is already paid.');
        }

        return DB::transaction(function () use ($i, $data, $user) {
            $impute = ($data['impute_withholdings'] ?? true)
                ? min((float) $i->amount, self::withholdingsAvailable((int) $i->fiscal_year, $data['paid_at'])) : 0.0;
            $cash = self::r((float) $i->amount - $impute);
            $label = "Acompte provisionnel {$i->number}/{$i->fiscal_year}";

            $entry = $cash > 0 ? AccountingService::post(
                lines: [
                    ['account' => AccountMap::code('provisional_tax'), 'debit' => $cash, 'label' => $label],
                    ['account' => self::treasury($data), 'credit' => $cash, 'label' => $label],
                ],
                user: $user,
                memo: $label.(($data['receipt_number'] ?? '') !== '' ? " — quittance {$data['receipt_number']}" : ''),
                referenceType: 'provisional_installment', referenceId: $i->id, date: $data['paid_at'],
                journalCode: ($data['payment_method'] ?? '') === Payment::METHOD_CASH ? Journal::CASH : Journal::BANK,
            ) : null;

            $i->update([
                'status' => 'paid',
                'withholdings_imputed' => self::r($impute),
                'paid_amount' => $cash,
                'paid_at' => $data['paid_at'],
                'receipt_number' => $data['receipt_number'] ?? '',
                'payment_method' => $data['payment_method'] ?? '',
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'payment_entry_id' => $entry?->id,
            ]);
            self::markCalendar('provisional_installment', $i->due_date->format('Y-m'), $data, $cash, $user);

            return $i->refresh();
        });
    }

    private static function treasury(array $data): string
    {
        if (($data['payment_method'] ?? '') === Payment::METHOD_CASH) {
            return AccountMap::code('cash');
        }

        return BankAccount::find($data['bank_account_id'] ?? 0)?->glAccount?->code ?? AccountMap::code('bank');
    }

    /** Tick the deadline in the fiscal calendar. */
    private static function markCalendar(string $code, string $dueMonth, array $data, float $amount, User $user): void
    {
        $o = FiscalObligation::where('code', $code)->first();
        if ($o && in_array((int) substr($dueMonth, 5, 2), array_map('intval', $o->months ?? []), true)) {
            FiscalCalendarService::markDone($o, $dueMonth, [
                'done_at' => $data['paid_at'], 'amount' => $amount, 'reference' => $data['receipt_number'] ?? '',
            ], $user);
        }
    }
}
