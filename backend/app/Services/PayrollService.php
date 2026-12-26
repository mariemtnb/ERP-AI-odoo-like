<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\BankAccount;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\Journal;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PayrollSetting;
use App\Models\PayslipLine;
use App\Models\SocialScheme;
use App\Models\User;
use App\Services\TunisianPayrollTax;
use App\Support\AccountMap;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Payroll ("gestion de paie"), advances and bonuses.
 *
 * The money maths in one place, and every step that moves money posts a
 * balanced accounting entry through the configurable mapping — the same
 * discipline as sales, purchases and treasury. No tax or social-charge rate is
 * hardcoded: they come from the payroll settings and the social schemes.
 */
class PayrollService
{
    // ---------------- advances ----------------

    /**
     * Register an advance request. Pending until approved — nothing is posted
     * and no money moves yet.
     */
    public static function requestAdvance(
        Employee $employee,
        float $amount,
        User $user,
        ?string $requestDate = null,
        string $reason = '',
        string $method = 'cash',
        ?int $bankAccountId = null,
        string $kind = EmployeeAdvance::KIND_ACOMPTE,
        ?float $monthlyAmount = null,
    ): EmployeeAdvance {
        if ($amount <= 0) {
            throw new InvalidTransition('The advance amount must be greater than zero.');
        }

        $cap = PayAutomationService::monthlyCap((float) $employee->base_salary);
        if ($kind === EmployeeAdvance::KIND_ADVANCE && $monthlyAmount > $cap) {
            throw new InvalidTransition('An advance is taken back by one tenth of the pay at most: '.number_format($cap, 3, '.', '').' a month (Labour Code, art. 150).');
        }

        return EmployeeAdvance::create([
            'kind' => $kind,
            'monthly_amount' => $monthlyAmount > 0 ? round($monthlyAmount, 3) : null,
            'number' => DocumentService::nextNumber('ADV', EmployeeAdvance::class),
            'employee_id' => $employee->id,
            'amount' => round($amount, 3),
            'request_date' => $requestDate ?? now()->toDateString(),
            'reason' => $reason,
            'method' => $method,
            'bank_account_id' => $bankAccountId,
            'status' => EmployeeAdvance::STATUS_PENDING,
            'created_by' => $user->id,
        ]);
    }

    /**
     * Approve and pay an advance: money goes out now, and the amount sits as
     * "owed by the employee" until it is taken back from a payslip.
     *
     *   Dr Employee advances (asset)  /  Cr Cash or Bank
     */
    public static function payAdvance(EmployeeAdvance $advance, User $user, ?string $date = null): EmployeeAdvance
    {
        if ($advance->status !== EmployeeAdvance::STATUS_PENDING) {
            throw new InvalidTransition("Only a pending advance can be paid (status: {$advance->status}).");
        }

        return DB::transaction(function () use ($advance, $user, $date) {
            $treasury = $advance->method === 'bank_transfer'
                ? (BankAccount::find($advance->bank_account_id)?->glAccount?->code ?? AccountMap::code('bank'))
                : AccountMap::code('cash');

            $entry = AccountingService::post(
                lines: [
                    ['account' => AccountMap::code('employee_advances'), 'debit' => $advance->amount, 'label' => "Advance {$advance->number}"],
                    ['account' => $treasury, 'credit' => $advance->amount, 'label' => "Advance {$advance->number}"],
                ],
                user: $user,
                memo: "Advance on salary to {$advance->employee?->fullName()}" . ($advance->reason ? " — {$advance->reason}" : ''),
                referenceType: 'employee_advance',
                referenceId: $advance->id,
                date: $date,
                journalCode: Journal::PAYROLL,
            );

            $advance->update([
                'status' => EmployeeAdvance::STATUS_PAID,
                'paid_at' => $date ?? now()->toDateString(),
                'approved_by' => $user->id,
                'journal_entry_id' => $entry?->id,
            ]);

            return $advance->refresh();
        });
    }

    public static function cancelAdvance(EmployeeAdvance $advance): EmployeeAdvance
    {
        if ($advance->status !== EmployeeAdvance::STATUS_PENDING) {
            throw new InvalidTransition('Only a pending advance can be cancelled.');
        }
        $advance->update(['status' => EmployeeAdvance::STATUS_CANCELLED]);

        return $advance->refresh();
    }

    // ---------------- pay runs ----------------

    /**
     * Open a draft run for a month and generate one payslip per active
     * employee, pre-filled with their base salary and an automatic line to
     * start recovering any outstanding advance.
     */
    public static function createRun(string $periodMonth, User $user, string $label = ''): PayrollRun
    {
        $month = Carbon::parse($periodMonth)->startOfMonth();

        return DB::transaction(function () use ($month, $user, $label) {
            if (PayrollRun::whereDate('period_month', $month->toDateString())
                ->where('status', '!=', PayrollRun::STATUS_PAID)->exists()) {
                throw new InvalidTransition('An open payroll run already exists for this month.');
            }

            $run = PayrollRun::create([
                'number' => DocumentService::nextNumber('PR', PayrollRun::class),
                'period_month' => $month->toDateString(),
                'label' => $label ?: $month->translatedFormat('F Y'),
                'created_by' => $user->id,
            ]);

            foreach (Employee::where('is_active', true)->get() as $employee) {
                $slip = Payslip::create([
                    'payroll_run_id' => $run->id,
                    'employee_id' => $employee->id,
                    'base_salary' => PayAutomationService::salaryFor($employee, $month->copy()),
                ]);

                PayAutomationService::recoverAdvances($slip);
                WorkTimeService::sync($slip);
                self::recomputePayslip($slip);
            }

            return self::recomputeRun($run);
        });
    }

    /** Add a bonus (prime) or a deduction line to a payslip in a draft run. */
    public static function addLine(
        Payslip $payslip,
        string $type,
        string $label,
        float $amount,
        bool $isBonus = false,
        ?int $advanceId = null,
        ?PayrollItem $item = null,
        array $extra = [],
    ): Payslip {
        if ($payslip->run->status !== PayrollRun::STATUS_DRAFT) {
            throw new InvalidTransition('Lines can only be changed while the run is a draft.');
        }
        if (! in_array($type, [PayslipLine::EARNING, PayslipLine::DEDUCTION], true)) {
            throw new InvalidTransition('A line is either an earning or a deduction.');
        }
        if ($amount <= 0) {
            throw new InvalidTransition('The line amount must be greater than zero.');
        }

        return DB::transaction(function () use ($payslip, $type, $label, $amount, $isBonus, $advanceId, $item, $extra) {
            PayslipLine::create([
                'payslip_id' => $payslip->id,
                'type' => $type,
                'label' => $label,
                'amount' => round($amount, 3),
                'is_bonus' => $isBonus,
                'employee_advance_id' => $advanceId,
            ] + $extra + ($item ? ['item_code' => $item->code, 'social' => $item->social, 'permanent' => $item->permanent, 'taxable' => $item->taxable, 'one_off' => $item->one_off] : []));
            self::recomputePayslip($payslip);
            self::recomputeRun($payslip->run);

            return $payslip->refresh();
        });
    }

    /**
     * Add a pay item (rubrique) from the catalogue. `value` is an amount or a
     * percentage of the base salary, `score` the performance score in %.
     */
    public static function addItem(Payslip $payslip, PayrollItem $item, ?float $value = null, float $score = 100): Payslip
    {
        $value ??= (float) $item->default_value;
        $label = self::itemLabel($item, $value, $score);
        $extra = $item->calc === 'fixed' ? [] : ['rate_percent' => $value];

        return self::addLine($payslip, $item->type, $label, $item->amountFor((float) $payslip->base_salary, $value, $score),
            $item->type === PayslipLine::EARNING, null, $item, $extra + ($item->calc === 'score' ? ['score_percent' => $score] : []));
    }

    /** "Prime de rendement — 10 % × note 80 %". */
    public static function itemLabel(PayrollItem $item, float $value, float $score): string
    {
        $num = fn (float $n) => rtrim(rtrim(number_format($n, 2, ',', ''), '0'), ',');

        return $item->name.match ($item->calc) {
            'percent' => ' — '.$num($value).' %',
            'score' => ' — '.$num($value).' % × note '.$num($score).' %',
            default => '',
        };
    }

    /**
     * Overtime on a payslip: hours × hourly rate × (1 + rate %). The hourly
     * rate is the base salary over the monthly hours of the weekly regime
     * (48 h → 208 h a month). The rate comes from the payroll settings.
     */
    public static function addOvertime(Payslip $payslip, float $hours, string $rateCode): Payslip
    {
        if ($payslip->run->status !== PayrollRun::STATUS_DRAFT) {
            throw new InvalidTransition('Lines can only be changed while the run is a draft.');
        }
        if ($hours <= 0) {
            throw new InvalidTransition('Overtime hours must be greater than zero.');
        }
        $settings = PayrollSetting::current();
        $rate = collect($settings->overtimeRates())->firstWhere('code', $rateCode);
        if (! $rate) {
            throw new InvalidTransition("Unknown overtime rate: {$rateCode}.");
        }
        $hourly = (float) $payslip->base_salary / $settings->monthlyHours();
        $amount = round($hours * $hourly * (1 + (float) $rate['rate'] / 100), 3);
        if ($amount <= 0) {
            throw new InvalidTransition('The payslip has no base salary to compute overtime from.');
        }

        return DB::transaction(function () use ($payslip, $hours, $rate, $amount) {
            PayslipLine::create([
                'payslip_id' => $payslip->id,
                'type' => PayslipLine::EARNING,
                'label' => $rate['label'].' — '.rtrim(rtrim(number_format($hours, 2, ',', ''), '0'), ',').' h',
                'amount' => $amount,
                'kind' => 'overtime',
                'hours' => $hours,
                'rate_percent' => (float) $rate['rate'],
            ]);
            self::recomputePayslip($payslip);
            self::recomputeRun($payslip->run);

            return $payslip->refresh();
        });
    }

    public static function removeLine(PayslipLine $line): Payslip
    {
        $payslip = $line->payslip;
        if ($payslip->run->status !== PayrollRun::STATUS_DRAFT) {
            throw new InvalidTransition('Lines can only be changed while the run is a draft.');
        }
        if ($line->auto) {
            throw new InvalidTransition('This line is worked out by itself: change the hours, the absence or the repeating bonus it comes from.');
        }

        return DB::transaction(function () use ($line, $payslip) {
            $line->delete();
            self::recomputePayslip($payslip);
            self::recomputeRun($payslip->run);

            return $payslip->refresh();
        });
    }

    /**
     * Approve a run: post the whole payroll to the ledger in one entry.
     *
     *   Dr Salary expense       = Σ gross (base + bonuses − time not worked)
     *   Cr Salaries payable     = Σ net
     *   Cr Employee advances    = Σ advance recovered   (relieves the asset)
     *   Cr Payroll deductions   = Σ other deductions
     */
    public static function approveRun(PayrollRun $run, User $user, ?string $date = null): PayrollRun
    {
        if ($run->status !== PayrollRun::STATUS_DRAFT) {
            throw new InvalidTransition("Only a draft run can be approved (status: {$run->status}).");
        }
        self::syncTime($run);
        $run->refresh()->load('payslips.lines');
        if ($run->payslips->isEmpty()) {
            throw new InvalidTransition('This run has no payslips.');
        }

        return DB::transaction(function () use ($run, $user, $date) {
            $gross = round((float) $run->payslips->sum('gross_pay'), 3);
            $net = round((float) $run->payslips->sum('net_pay'), 3);
            $advance = round((float) $run->payslips->sum('advance_recovered'), 3);
            $deductions = round((float) $run->payslips->sum('deductions_total'), 3);
            // Owed to the CNSS and to the CNRPS separately, employee and employer shares.
            $social = $run->payslips->groupBy(fn ($p) => $p->social_fund === 'cnrps' ? 'cnrps' : 'cnss')
                ->map(fn ($g) => [round((float) $g->sum('cnss_employee'), 3), round((float) $g->sum('cnss_employer'), 3)]);
            $tax = round((float) $run->payslips->sum('irpp') + (float) $run->payslips->sum('css'), 3);
            // Employer charges on top of gross: CNSS employer share, TFP, FOPROLOS.
            $profile = \App\Models\CompanyProfile::current();
            $cnssEmployer = round((float) $run->payslips->sum('cnss_employer'), 3);
            $tfp = round($gross * (float) $profile->tfp_rate / 100, 3);
            $foprolos = round($gross * (float) $profile->foprolos_rate / 100, 3);

            // Gross (debit) is split across everything credited: net to the
            // employees, recovered advances, other deductions, and the CNSS /
            // IRPP+CSS withholdings now owed to the collecting bodies.
            $lines = [
                ['account' => AccountMap::code('salary_expense'), 'debit' => $gross, 'label' => "Payroll {$run->number}"],
                ['account' => AccountMap::code('salaries_payable'), 'credit' => $net, 'label' => "Net pay {$run->number}"],
            ];
            if ($advance > 0) {
                $lines[] = ['account' => AccountMap::code('employee_advances'), 'credit' => $advance, 'label' => "Advances recovered {$run->number}"];
            }
            if ($deductions > 0) {
                $lines[] = ['account' => AccountMap::code('payroll_deductions'), 'credit' => $deductions, 'label' => "Deductions {$run->number}"];
            }
            foreach ($social as $fund => [$withheld]) {
                if ($withheld > 0) {
                    $lines[] = ['account' => AccountMap::code("{$fund}_payable"), 'credit' => $withheld, 'label' => strtoupper($fund)." withheld {$run->number}"];
                }
            }
            if ($tax > 0) {
                $lines[] = ['account' => AccountMap::code('income_tax_payable'), 'credit' => $tax, 'label' => "IRPP & CSS withheld {$run->number}"];
            }
            foreach ($social as $fund => [, $share]) {
                if ($share > 0) {
                    $label = strtoupper($fund)." employer {$run->number}";
                    $lines[] = ['account' => AccountMap::code('social_charges_expense'), 'debit' => $share, 'label' => $label];
                    $lines[] = ['account' => AccountMap::code("{$fund}_payable"), 'credit' => $share, 'label' => $label];
                }
            }
            if ($tfp + $foprolos > 0) {
                $lines[] = ['account' => AccountMap::code('taxes_expense'), 'debit' => round($tfp + $foprolos, 3), 'label' => "TFP & FOPROLOS {$run->number}"];
                $lines[] = ['account' => AccountMap::code('payroll_taxes_payable'), 'credit' => round($tfp + $foprolos, 3), 'label' => "TFP & FOPROLOS {$run->number}"];
            }

            $entry = AccountingService::post(
                lines: $lines,
                user: $user,
                memo: "Payroll {$run->label}",
                referenceType: 'payroll_run',
                referenceId: $run->id,
                date: $date ?? $run->period_month->endOfMonth()->toDateString(),
                journalCode: Journal::PAYROLL,
            );

            // Relieve the recovered advances against their source records.
            foreach ($run->payslips as $slip) {
                foreach ($slip->lines->whereNotNull('employee_advance_id') as $line) {
                    $adv = EmployeeAdvance::find($line->employee_advance_id);
                    if (! $adv) {
                        continue;
                    }
                    $recovered = round((float) $adv->recovered_amount + (float) $line->amount, 3);
                    $adv->update([
                        'recovered_amount' => $recovered,
                        'status' => $recovered >= (float) $adv->amount - 0.0005
                            ? EmployeeAdvance::STATUS_RECOVERED
                            : $adv->status,
                    ]);
                }
                $slip->update(['status' => 'approved']);
            }

            $run->update([
                'status' => PayrollRun::STATUS_APPROVED,
                'gross_total' => $gross,
                'net_total' => $net,
                'cnss_employer_total' => $cnssEmployer,
                'tfp_total' => $tfp,
                'foprolos_total' => $foprolos,
                'journal_entry_id' => $entry?->id,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);

            return $run->refresh();
        });
    }

    /**
     * Pay an approved run: the net leaves the treasury.
     *   Dr Salaries payable  /  Cr Bank or Cash
     */
    public static function payRun(
        PayrollRun $run,
        User $user,
        string $method = 'bank_transfer',
        ?int $bankAccountId = null,
        ?string $date = null,
    ): PayrollRun {
        if ($run->status !== PayrollRun::STATUS_APPROVED) {
            throw new InvalidTransition("Only an approved run can be paid (status: {$run->status}).");
        }

        return DB::transaction(function () use ($run, $user, $method, $bankAccountId, $date) {
            $treasury = $method === 'cash'
                ? AccountMap::code('cash')
                : (BankAccount::find($bankAccountId)?->glAccount?->code ?? AccountMap::code('bank'));

            AccountingService::post(
                lines: [
                    ['account' => AccountMap::code('salaries_payable'), 'debit' => $run->net_total, 'label' => "Salaries paid {$run->number}"],
                    ['account' => $treasury, 'credit' => $run->net_total, 'label' => "Salaries paid {$run->number}"],
                ],
                user: $user,
                memo: "Salaries paid — {$run->label}",
                referenceType: 'payroll_run',
                referenceId: $run->id,
                date: $date,
                journalCode: Journal::PAYROLL,
            );

            $run->payslips()->update(['status' => 'paid']);
            $run->update(['status' => PayrollRun::STATUS_PAID, 'paid_at' => now()]);

            return $run->refresh();
        });
    }

    // ---------------- recompute helpers ----------------

    public static function recomputePayslip(Payslip $slip): Payslip
    {
        $slip->load('lines', 'employee', 'run');
        $earnings = round((float) $slip->lines->where('type', PayslipLine::EARNING)->sum('amount'), 3);
        // Deduction lines split: those recovering an advance vs the rest.
        $advanceRecovered = round((float) $slip->lines
            ->where('type', PayslipLine::DEDUCTION)
            ->whereNotNull('employee_advance_id')->sum('amount'), 3);
        $deductions = round((float) $slip->lines
            ->where('type', PayslipLine::DEDUCTION)
            ->whereNull('employee_advance_id')->sum('amount'), 3);

        $lost = round((float) $slip->lines->where('type', PayslipLine::REDUCTION)->sum('amount'), 3);
        $gross = round(max(0.0, (float) $slip->base_salary + $earnings - $lost), 3);

        // Statutory Tunisian charges withheld from the gross: social security
        // (employee share, CNSS or CNRPS), income tax (IRPP) and the solidarity levy (CSS).
        [$scheme, $tax] = self::charges($slip->employee, (float) $slip->base_salary, $gross, $slip->lines);

        $net = round($gross
            - $tax['cnss_employee'] - $tax['irpp'] - $tax['css']
            - $deductions - $advanceRecovered, 3);

        $slip->update([
            'earnings_total' => $earnings,
            'deductions_total' => $deductions,
            'advance_recovered' => $advanceRecovered,
            'gross_pay' => $gross,
            'cnss_employee' => $tax['cnss_employee'],
            'cnss_employer' => $tax['cnss_employer'],
            'taxable_base' => $tax['taxable_base'],
            'irpp' => $tax['irpp'],
            'css' => $tax['css'],
            'net_pay' => $net,
            'absence_total' => $lost,
            'social_fund' => $scheme?->fund ?? 'none',
            'social_label' => $scheme ? mb_substr($scheme->name, 0, 160) : '',
            'social_base' => $tax['social_base'],
            'social_detail' => $tax['detail'],
        ] + self::leaveSnapshot($slip));

        return $slip->refresh();
    }

    /**
     * Contributions and tax of a month from its lines.
     *
     * @param  \Illuminate\Support\Collection<int, PayslipLine>  $lines
     * @return array{0: ?SocialScheme, 1: array}
     */
    public static function charges(?Employee $employee, float $base, float $gross, \Illuminate\Support\Collection $lines): array
    {
        $added = $lines->where('type', PayslipLine::EARNING);
        $once = $added->where('one_off', true);
        $sum = fn ($set, string $flag, bool $is) => (float) $set->where($flag, $is)->sum('amount');
        $scheme = $employee ? SocialScheme::resolve($employee->social_fund, $employee->social_scheme_id) : SocialScheme::resolve('cnss', null);

        return [$scheme, TunisianPayrollTax::computeFor(
            $scheme,
            $gross - $sum($added, 'social', false),
            $base + $sum($added, 'permanent', true),
            $gross - $sum($added, 'taxable', false),
            (bool) ($employee?->head_of_family ?? false),
            (int) ($employee?->dependent_children ?? 0),
            ['social' => $sum($once, 'social', true), 'permanent' => $sum($once, 'permanent', true), 'taxable' => $sum($once, 'taxable', true)],
        )];
    }

    /**
     * Bring a draft run up to date with what changed since it was opened: hours
     * and absences, the salary, the repeating bonuses, the back pay, and the
     * employee's scheme and family situation.
     */
    public static function syncTime(PayrollRun $run): void
    {
        if ($run->status !== PayrollRun::STATUS_DRAFT) {
            return;
        }
        foreach ($run->payslips()->with('employee', 'run')->get() as $slip) {
            if ($slip->employee) {
                $slip->update(['base_salary' => PayAutomationService::salaryFor($slip->employee, Carbon::parse($slip->run->period_month))]);
            }
            WorkTimeService::sync($slip);
            self::recomputePayslip($slip);
        }
        self::recomputeRun($run);
    }

    /**
     * A payslip on paper, nothing saved: every step from the base salary to
     * the net and to what the employer really pays.
     */
    public static function simulate(array $d): array
    {
        $base = (float) $d['base_salary'];
        $bonus = (float) ($d['bonus'] ?? 0);
        $lost = min($base, (float) ($d['absence'] ?? 0));
        $gross = round($base + $bonus - $lost, 3);
        $scheme = SocialScheme::resolve($d['social_fund'] ?? 'cnss', $d['social_scheme_id'] ?? null);
        $tax = TunisianPayrollTax::computeFor($scheme, $gross, $base, $gross, (bool) ($d['head_of_family'] ?? false), (int) ($d['dependent_children'] ?? 0));
        $profile = \App\Models\CompanyProfile::current();
        $tfp = round($gross * (float) $profile->tfp_rate / 100, 3);
        $foprolos = round($gross * (float) $profile->foprolos_rate / 100, 3);

        return $tax + [
            'base_salary' => $base, 'bonus' => $bonus, 'absence' => $lost, 'gross' => $gross,
            'net' => round($gross - $tax['cnss_employee'] - $tax['irpp'] - $tax['css'], 3),
            'tfp' => $tfp, 'foprolos' => $foprolos, 'employer_cost' => round($gross + $tax['cnss_employer'] + $tfp + $foprolos, 3),
            'scheme' => $scheme?->toApi(),
        ];
    }

    /** Leave balance at the end of the payslip's month, printed on the payslip. */
    private static function leaveSnapshot(Payslip $slip): array
    {
        if (! $slip->employee || ! $slip->run) {
            return [];
        }
        $bal = HrService::leaveBalance($slip->employee, Carbon::parse($slip->run->period_month)->endOfMonth()->toDateString());

        return ['leave_accrued' => $bal['allowance'], 'leave_taken' => $bal['used'], 'leave_balance' => $bal['remaining']];
    }

    public static function recomputeRun(PayrollRun $run): PayrollRun
    {
        $run->load('payslips');
        $run->update([
            'gross_total' => round((float) $run->payslips->sum('gross_pay'), 3),
            'net_total' => round((float) $run->payslips->sum('net_pay'), 3),
        ]);

        return $run->refresh();
    }
}
