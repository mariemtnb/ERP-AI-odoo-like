<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\BankAccount;
use App\Models\CnssDeclaration;
use App\Models\CompanyProfile;
use App\Models\Employee;
use App\Models\FiscalObligation;
use App\Models\Journal;
use App\Models\Payment;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\User;
use App\Support\AccountMap;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Payroll declarations: CNSS quarterly declaration (with the CNSS télédéclaration
 * file) and the salaries side of the annual déclaration de l'employeur.
 */
class PayrollDeclarationService
{
    /** Payslips of approved/paid runs whose month falls in [from, to]. */
    public static function payslips(string $from, string $to): Collection
    {
        return Payslip::with(['employee', 'run'])
            ->whereIn('payroll_run_id', PayrollRun::whereIn('status', [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID])
                ->whereBetween('period_month', [$from, $to])->select('id'))
            ->get();
    }

    private static function r(float $n): float
    {
        return round($n, Money::SCALE);
    }

    /** Keep only digits. */
    public static function digits(?string $s): string
    {
        return preg_replace('/\D/', '', (string) $s) ?? '';
    }

    /** ASCII, upper case, no accents — the official files are plain ASCII. */
    public static function ascii(?string $s): string
    {
        $s = (string) $s;
        $t = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) : false;
        $t = $t === false ? preg_replace('/[^\x20-\x7E]/', '', $s) : $t;

        return strtoupper(preg_replace('/[^\x20-\x7E]/', '', (string) $t));
    }

    // ===================================================================== CNSS

    public static function quarterRange(int $year, int $quarter): array
    {
        $start = Carbon::create($year, ($quarter - 1) * 3 + 1, 1);

        return [$start->toDateString(), $start->copy()->addMonthsNoOverflow(2)->endOfMonth()->toDateString()];
    }

    public static function computeCnss(int $year, int $quarter): array
    {
        [$from, $to] = self::quarterRange($year, $quarter);
        // CNRPS and uninsured employees are not declared to the CNSS.
        $slips = self::payslips($from, $to)->where('social_fund', 'cnss');
        $firstMonth = ($quarter - 1) * 3 + 1;

        $rows = [];
        foreach ($slips->groupBy('employee_id') as $employeeId => $group) {
            $e = $group->first()->employee;
            $months = [0.0, 0.0, 0.0];
            foreach ($group as $s) {
                $months[(int) $s->run->period_month->month - $firstMonth] += (float) $s->social_base;
            }
            $rows[] = [
                'employee_id' => (int) $employeeId,
                'code' => $e?->code,
                'name' => $e?->fullName(),
                'cin' => $e?->cin ?? '',
                'cnss_number' => $e?->cnss_number ?? '',
                'months' => array_map(fn ($m) => self::r($m), $months),
                'salary' => self::r(array_sum($months)),
                'employee_share' => self::r($group->sum('cnss_employee')),
                'employer_share' => self::r($group->sum('cnss_employer')),
            ];
        }
        usort($rows, fn ($a, $b) => strcmp((string) $a['name'], (string) $b['name']));

        $employee = self::r(array_sum(array_column($rows, 'employee_share')));
        $employer = self::r(array_sum(array_column($rows, 'employer_share')));

        return [
            'year' => $year,
            'quarter' => $quarter,
            'from' => $from,
            'to' => $to,
            'rows' => $rows,
            'total_salaries' => self::r(array_sum(array_column($rows, 'salary'))),
            'employee_share' => $employee,
            'employer_share' => $employer,
            'total_due' => self::r($employee + $employer),
            'missing_cnss_number' => array_values(array_map(fn ($r) => $r['name'],
                array_filter($rows, fn ($r) => strlen(self::digits($r['cnss_number'])) !== 10))),
        ];
    }

    public static function cnssDueDate(int $year, int $quarter): Carbon
    {
        $month = $quarter === 4 ? 1 : $quarter * 3 + 1;
        $y = $quarter === 4 ? $year + 1 : $year;
        $o = FiscalObligation::where('code', 'cnss_quarterly')->first();

        return $o ? FiscalCalendarService::dueDate($o, sprintf('%d-%02d', $y, $month))
            : FiscalCalendarService::workingDay(Carbon::create($y, $month, 15));
    }

    public static function createCnss(int $year, int $quarter, User $user): CnssDeclaration
    {
        [, $to] = self::quarterRange($year, $quarter);
        if (Carbon::parse($to)->gte(now()->startOfDay())) {
            throw new InvalidTransition("Q{$quarter} {$year} is not over yet.");
        }
        if (CnssDeclaration::where('year', $year)->where('quarter', $quarter)->exists()) {
            throw new InvalidTransition("Q{$quarter} {$year} already has a declaration.");
        }
        $data = self::computeCnss($year, $quarter);

        return CnssDeclaration::create([
            'year' => $year, 'quarter' => $quarter, 'data' => $data,
            'total_salaries' => $data['total_salaries'], 'total_due' => $data['total_due'],
            'due_date' => self::cnssDueDate($year, $quarter)->toDateString(),
            'created_by' => $user->id,
        ]);
    }

    public static function refreshCnss(CnssDeclaration $d): CnssDeclaration
    {
        if ($d->status !== 'draft') {
            throw new InvalidTransition('Only a draft declaration can be recomputed.');
        }
        $data = self::computeCnss((int) $d->year, (int) $d->quarter);
        $d->update(['data' => $data, 'total_salaries' => $data['total_salaries'], 'total_due' => $data['total_due']]);

        return $d->refresh();
    }

    public static function fileCnss(CnssDeclaration $d, string $filedAt): CnssDeclaration
    {
        if ($d->status !== 'draft') {
            throw new InvalidTransition('This declaration is already filed.');
        }
        self::refreshCnss($d);
        $d->update(['status' => 'filed', 'filed_at' => $filedAt]);

        return $d->refresh();
    }

    /** Pay the quarter: Dr CNSS à payer (employee + employer shares) / Cr treasury. */
    public static function payCnss(CnssDeclaration $d, array $data, User $user): CnssDeclaration
    {
        if ($d->status !== 'filed') {
            throw new InvalidTransition('File the declaration before paying it.');
        }
        $amount = self::r((float) $d->total_due);

        return DB::transaction(function () use ($d, $data, $user, $amount) {
            $label = "CNSS T{$d->quarter} {$d->year}";
            $entry = $amount > 0 ? AccountingService::post(
                lines: [
                    ['account' => AccountMap::code('cnss_payable'), 'debit' => $amount, 'label' => $label],
                    ['account' => self::treasury($data), 'credit' => $amount, 'label' => $label],
                ],
                user: $user,
                memo: $label.(($data['receipt_number'] ?? '') !== '' ? " — quittance {$data['receipt_number']}" : ''),
                referenceType: 'cnss_declaration', referenceId: $d->id, date: $data['paid_at'],
                journalCode: ($data['payment_method'] ?? '') === Payment::METHOD_CASH ? Journal::CASH : Journal::BANK,
            ) : null;
            $d->update([
                'status' => 'paid', 'paid_at' => $data['paid_at'], 'receipt_number' => $data['receipt_number'] ?? '',
                'payment_method' => $data['payment_method'] ?? '', 'bank_account_id' => $data['bank_account_id'] ?? null,
                'payment_entry_id' => $entry?->id,
            ]);
            $o = FiscalObligation::where('code', 'cnss_quarterly')->first();
            if ($o) {
                $due = $d->due_date->format('Y-m');
                if (in_array((int) substr($due, 5, 2), array_map('intval', $o->months ?? []), true)) {
                    FiscalCalendarService::markDone($o, $due, ['done_at' => $data['paid_at'], 'amount' => $amount,
                        'reference' => $data['receipt_number'] ?? ''], $user);
                }
            }

            return $d->refresh();
        });
    }

    /**
     * CNSS télédéclaration file ("Trace d'enregistrement du support magnétique
     * des télédéclarations de salaires"): one 80-character line per employee:
     *   employer matricule 6 + clé 2 | code d'exploitation 2 | assuré matricule 8
     *   + clé 2 | trimestre 1 | année 2 | salaire trimestriel 8 (millimes) |
     *   n° chez employeur 6 (zeros) | identité 34 (prénom nom) | page 3 | ligne 2
     *   | zone vierge 4 — 12 lines per page, CR LF after each line.
     *
     * @throws InvalidTransition when an identifier is missing
     */
    public static function cnssFile(CnssDeclaration $d): string
    {
        $p = CompanyProfile::current();
        $employer = self::digits($p->cnss_employer_number);
        if (strlen($employer) !== 8) {
            throw new InvalidTransition('Set the CNSS employer number (8 digits: matricule 6 + clé 2) in Localisation.');
        }
        $data = $d->data;
        if (! empty($data['missing_cnss_number'])) {
            throw new InvalidTransition('Missing or invalid CNSS number (10 digits) for: '.implode(', ', $data['missing_cnss_number']).'.');
        }
        $code = str_pad(self::digits($p->cnss_operating_code ?: '00'), 2, '0', STR_PAD_LEFT);

        $lines = [];
        foreach (array_values($data['rows']) as $i => $row) {
            $millimes = (int) round($row['salary'] * 1000);
            if ($millimes > 99999999) {
                throw new InvalidTransition("Quarterly salary too large for the CNSS file: {$row['name']}.");
            }
            $employee = Employee::find($row['employee_id']);
            $identity = trim(self::ascii(($employee?->first_name ?? '').' '.($employee?->last_name ?? '')));
            $lines[] = $employer                                         // 8
                .$code                                                    // 2
                .self::digits($row['cnss_number'])                        // 10
                .(string) $d->quarter                                     // 1
                .substr((string) $d->year, -2)                            // 2
                .str_pad((string) $millimes, 8, '0', STR_PAD_LEFT)        // 8
                .'000000'                                                 // 6
                .str_pad(substr($identity, 0, 34), 34)                    // 34
                .str_pad((string) (intdiv($i, 12) + 1), 3, '0', STR_PAD_LEFT)  // 3
                .str_pad((string) ($i % 12 + 1), 2, '0', STR_PAD_LEFT)    // 2
                .'    ';                                                  // 4
        }

        return implode("\r\n", $lines).($lines ? "\r\n" : '');
    }

    private static function treasury(array $data): string
    {
        if (($data['payment_method'] ?? '') === Payment::METHOD_CASH) {
            return AccountMap::code('cash');
        }

        return BankAccount::find($data['bank_account_id'] ?? 0)?->glAccount?->code ?? AccountMap::code('bank');
    }
}
