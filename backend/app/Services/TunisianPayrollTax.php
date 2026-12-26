<?php

namespace App\Services;

use App\Models\PayrollSetting;
use App\Models\SocialScheme;

/**
 * Tunisian statutory payroll calculation: social contributions (CNSS or
 * CNRPS), IRPP (income tax) and CSS (solidarity contribution), from a month's pay.
 *
 * The method mirrors how a Tunisian payslip is actually built:
 *
 *   1. Social contributions = base × rate, employee share withheld, employer
 *      share on top (shown for reporting, not withheld from pay). The base
 *      depends on the scheme:
 *        CNSS   the pay really earned (absences reduce it, overtime adds)
 *        CNRPS  the permanent pay, kept whole when part of it is not paid
 *               (law 85-12, art. 10 and 11)
 *        fixed  a set amount, for schemes that do not follow the salary
 *   2. Professional-expense abatement = (taxable pay − contributions) × rate, annually capped
 *   3. Monthly taxable   = taxable pay − contributions − abatement
 *   4. Annualise (×12), subtract family relief, apply the progressive scale,
 *      then bring the tax back to a month (÷12). CSS is a flat rate on the same
 *      annual taxable base.
 *
 * Every rate, cap, relief and bracket is data, so updating the figures when
 * the finance law changes needs no code change.
 */
class TunisianPayrollTax
{
    /** The general CNSS scheme on a plain gross salary. */
    public static function compute(float $grossMonthly, bool $headOfFamily = false, int $children = 0): array
    {
        return self::computeFor(SocialScheme::resolve('cnss', null), $grossMonthly, $grossMonthly, $grossMonthly, $headOfFamily, $children);
    }

    /**
     * @param  float  $earnedBase     pay in the CNSS base
     * @param  float  $permanentBase  pay in the CNRPS base
     * @param  float  $taxableGross   pay in the IRPP base
     * @param  array{social?: float, permanent?: float, taxable?: float}  $once  the part of each base paid only once (13th month, back pay)
     * @return array{steps: array, cnss_employee: float, cnss_employer: float, taxable_base: float, irpp: float, css: float, social_base: float, detail: list<array>, abatement: float, relief: float}
     */
    public static function computeFor(?SocialScheme $scheme, float $earnedBase, float $permanentBase, float $taxableGross, bool $headOfFamily = false, int $children = 0, array $once = []): array
    {
        $s = PayrollSetting::current();
        $gross = max(0.0, $taxableGross);

        $detail = [];
        $onceContribution = 0.0;
        foreach ($scheme?->contributions() ?? [] as $c) {
            $base = $scheme->base_mode === 'fixed' ? (float) $scheme->fixed_base
                : max(0.0, ($c['base'] ?? 'gross') === 'permanent' ? $permanentBase : $earnedBase);
            if ($scheme->base_mode !== 'fixed') {
                $onceContribution += (float) ($once[($c['base'] ?? 'gross') === 'permanent' ? 'permanent' : 'social'] ?? 0) * (float) $c['employee_rate'] / 100;
            }
            $detail[] = [
                'label' => $c['label'], 'base' => round($base, 3),
                'employee_rate' => (float) $c['employee_rate'], 'employer_rate' => (float) $c['employer_rate'],
                'employee' => round($base * (float) $c['employee_rate'] / 100, 3),
                'employer' => round($base * (float) $c['employer_rate'] / 100, 3),
            ];
        }
        $employee = array_sum(array_column($detail, 'employee'));
        $employer = array_sum(array_column($detail, 'employer'));

        // Pay after contributions, split between what comes every month and what comes once.
        $after = max(0.0, $gross - $employee);
        $afterOnce = min($after, max(0.0, (float) ($once['taxable'] ?? 0) - $onceContribution));
        $year = self::annual(($after - $afterOnce) * 12, $headOfFamily, $children);
        // A payment made once is not earned twelve times: its tax is that of the
        // year with it, minus that of the year without it.
        $with = $afterOnce > 0 ? self::annual(($after - $afterOnce) * 12 + $afterOnce, $headOfFamily, $children) : $year;
        $month = fn (string $k) => round($year[$k] / 12 + $with[$k] - $year[$k], 3);

        return [
            'cnss_employee' => round($employee, 3),
            'cnss_employer' => round($employer, 3),
            'taxable_base' => round($after - ($year['abatement'] / 12 + $with['abatement'] - $year['abatement']), 3),
            'irpp' => $month('irpp'),
            'css' => $month('css'),
            'social_base' => $detail[0]['base'] ?? 0.0,
            'detail' => $detail,
            'abatement' => $month('abatement'),
            'relief' => round($year['relief'], 3),
            'steps' => [
                'after_contributions' => round($after, 3),
                'year' => $year,
                'once' => $afterOnce > 0 ? ['amount' => round($afterOnce, 3), 'year' => $with,
                    'irpp' => round($with['irpp'] - $year['irpp'], 3), 'css' => round($with['css'] - $year['css'], 3)] : null,
            ],
        ];
    }

    /**
     * The tax of a whole year, step by step, from the yearly pay after contributions.
     *
     * @return array{income: float, abatement: float, taxable: float, head_relief: float, children: int, child_relief: float, relief: float, net: float, brackets: list<array>, irpp: float, css: float}
     */
    public static function annual(float $income, bool $headOfFamily, int $children): array
    {
        $s = PayrollSetting::current();
        // Professional expenses: a fraction of the pay, with a yearly ceiling.
        $abatement = min($income * $s->expense_abatement_rate, $s->expense_abatement_cap);
        $counted = max(0, min($children, (int) $s->max_children));
        $head = $headOfFamily ? (float) $s->head_of_family_deduction : 0.0;
        $kids = $counted * (float) $s->child_deduction;
        $net = max(0.0, $income - $abatement - $head - $kids);

        $brackets = [];
        $floor = 0.0;
        foreach ($s->irpp_brackets ?? [] as $b) {
            $part = max(0.0, min($net, $b['upto'] ?? INF) - $floor);
            $brackets[] = ['from' => $floor, 'upto' => $b['upto'], 'rate' => (float) $b['rate'], 'part' => round($part, 3), 'tax' => round($part * (float) $b['rate'], 3)];
            $floor = (float) ($b['upto'] ?? $floor);
        }

        return [
            'income' => $income, 'abatement' => $abatement, 'taxable' => $income - $abatement,
            'head_relief' => $head, 'children' => $counted, 'child_relief' => $kids, 'relief' => $head + $kids, 'net' => $net,
            'brackets' => $brackets, 'irpp' => self::progressive($net, $s->irpp_brackets ?? []), 'css' => $net * $s->css_rate,
        ];
    }

    /**
     * Progressive tax over marginal brackets. Each bracket is
     * { upto: number|null, rate: fraction }, ordered ascending; a null `upto`
     * is the open-ended top band.
     */
    private static function progressive(float $amount, array $brackets): float
    {
        $tax = 0.0;
        $floor = 0.0;

        foreach ($brackets as $b) {
            $ceiling = $b['upto'] ?? INF;
            if ($amount <= $floor) {
                break;
            }
            $slice = min($amount, $ceiling) - $floor;
            if ($slice > 0) {
                $tax += $slice * (float) $b['rate'];
            }
            $floor = $ceiling;
        }

        return $tax;
    }
}
