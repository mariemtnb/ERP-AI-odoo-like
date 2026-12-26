<?php

namespace App\Services\OfficialForms;

use App\Models\CompanyProfile;
use App\Models\CorporateTaxReturn;
use App\Models\Employee;
use App\Models\Payment;
use App\Models\ProvisionalInstallment;
use App\Models\TaxDeclaration;
use App\Models\WithholdingRate;
use App\Services\EmployerDeclarationService;
use App\Support\PrintLang;
use Carbon\Carbon;

/** What the ERP writes on each official form. Lines it has no figures for stay blank. */
class OfficialFormData
{
    /** Lines per sheet of the annexes of the déclaration de l'employeur. */
    private const ANNEX_ROWS = 21;

    private static function money(mixed $n, bool $zero = false): string
    {
        return ! $zero && abs((float) $n) < 0.0005 ? '' : number_format((float) $n, 3, ',', ' ');
    }

    private static function date(mixed $d): string
    {
        return $d ? Carbon::parse($d)->format('d/m/Y') : '';
    }

    /** ب = to pay, ف = credit. */
    private static function sign(float $n): string
    {
        return abs($n) < 0.0005 ? '' : ($n > 0 ? 'ب' : 'ف');
    }

    /** The company tax form writes م (due) where the others write ب. */
    private static function dueSign(float $n): string
    {
        return $n > 0 ? str_replace('ب', 'م', self::sign($n)) : self::sign($n);
    }

    /** "1234567A" in the eight boxes, from whatever form it was typed in. */
    private static function matricule(?string $id): string
    {
        return preg_match('/^(\d{7})\W*([A-Za-z]?)/', trim((string) $id), $m) ? $m[1].strtoupper($m[2]) : '';
    }

    /** @return array{matricule:string, vat_code:string, category:string, branch:string} */
    private static function identity(?string $taxId): array
    {
        $full = EmployerDeclarationService::fullTaxId($taxId);
        $parts = EmployerDeclarationService::parseTaxId($taxId);

        return ['matricule' => self::matricule($taxId), 'vat_code' => $full ? $full[8] : '',
            'category' => $parts[2] ?? '', 'branch' => $parts[3] ?? ''];
    }

    private static function legalPerson(?string $taxId): bool
    {
        return (EmployerDeclarationService::parseTaxId($taxId)[2] ?? '') === 'M';
    }

    private static function company(): array
    {
        $p = CompanyProfile::current();

        return [
            'name' => $p->legal_name ?: $p->trade_name,
            'address' => trim(($p->address ?? '').' '.($p->city ?? '')),
            'activity' => $p->activity,
            'matricule' => self::matricule($p->tax_id),
            'vat_code' => $p->vat_code, 'category' => $p->category_code, 'postal' => preg_replace('/\D/', '', (string) $p->postal_code),
            'place' => $p->city, 'recette' => $p->recette_name, 'recette_code' => $p->recette_code,
        ];
    }

    /** The box the tax office fills when it is paid. */
    private static function receipt(?string $number, mixed $paidAt): array
    {
        if (! $paidAt) {
            return [];
        }
        $d = Carbon::parse($paidAt);

        return ['payment_code' => '1', 'receipt' => (string) $number,
            'receipt.day' => $d->format('d'), 'receipt.month' => $d->format('m'), 'receipt.year' => $d->format('Y')];
    }

    // ------------------------------------------------------- déclaration mensuelle

    public static function monthly(TaxDeclaration $t): array
    {
        $d = $t->data;
        $c = $d['company'];
        [$year, $month] = explode('-', $t->period);
        $v = [
            'code' => (string) $t->kind, 'month' => $month, 'year' => $year,
            'name' => $c['name'] ?? '', 'address' => $c['address'] ?? '', 'activity' => $c['activity'] ?? '',
            'matricule' => self::matricule($c['tax_id'] ?? ''), 'vat_code' => $c['vat_code'] ?? '', 'category' => $c['category_code'] ?? '',
            'postal' => preg_replace('/\D/', '', (string) ($c['postal_code'] ?? '')),
        ];

        foreach (self::withholdingLines($t) as $key => $l) {
            $v["rs.{$key}.base"] = self::money($l['base']);
            $v["rs.{$key}.amount"] = self::money($l['amount']);
        }
        $v['rs.total'] = self::money($d['withholding']['total'] ?? 0);

        $tfp = $d['tfp'];
        $rate = abs($tfp['rate'] - 1) < 0.001 ? 1 : 2;
        $v["tfp.{$rate}.base"] = self::money($tfp['base']);
        $v["tfp.{$rate}.amount"] = $v['tfp.total'] = $v['tfp.rest'] = self::money($tfp['amount']);
        $v['tfp.sign'] = self::sign($tfp['amount']);
        $v['fop.base'] = self::money($d['foprolos']['base']);
        $v['fop.amount'] = self::money($d['foprolos']['amount']);

        $duty = $d['consumption'];
        $v['dc.0.base'] = self::money($duty['base'] ?? 0);
        $v['dc.0.due'] = $v['dc.total'] = $v['dc.final'] = self::money($duty['amount']);
        $v['dc.sign'] = $v['dc.sign2'] = self::sign($duty['amount']);

        $v += self::vat($d['vat']);
        $fodec = $d['other_turnover']['fodec'];
        $v['fodec.base'] = self::money($fodec['base']);
        $v['fodec.amount'] = $v['other.total'] = self::money($fodec['amount']);

        if ($d['stamp']['documents'] > 0) {
            $v['stamp.code'] = '3';
            $v['stamp.type'] = 'فواتير';
            $v['stamp.count'] = $v['stamp.count_total'] = (string) $d['stamp']['documents'];
            $v['stamp.amount'] = $v['stamp.amount_total'] = $v['stamp.total'] = self::money($d['stamp']['amount']);
        }

        $tcl = abs($d['tcl']['rate'] - 0.1) < 0.001 ? 'tcl1' : 'tcl';
        $v["{$tcl}.base"] = self::money($d['tcl']['base']);
        $v["{$tcl}.amount"] = self::money($d['tcl']['amount']);
        if ($tcl === 'tcl') {
            $v['tcl.total'] = $v['tcl.amount'];
        }

        foreach ($d['summary'] as $s) {
            foreach (['principal', 'due', 'total'] as $column) {
                $v["sum.{$s['key']}.{$column}"] = self::money($s['amount']);
            }
            $v['x.'.$s['key']] = $s['amount'] > 0.0005 ? 'X' : '';
        }
        // A month with TVA to declare is ticked even when it ends in credit.
        if (($d['vat']['collected'] ?? 0) > 0 || ($d['vat']['deductible'] ?? 0) > 0) {
            $v['x.vat'] = 'X';
        }
        $v['sum.total.principal'] = $v['sum.total.due'] = self::money($d['principal'], true);
        $v['sum.total.penalties'] = self::money($d['penalties'] ?? 0);
        $v['sum.total.total'] = self::money($d['total'], true);

        $firm = self::company();

        return $v + ['recette' => $t->recette_name ?: $firm['recette'], 'recette_code' => $t->recette_code ?: $firm['recette_code'],
            'place' => $firm['place'], 'date' => self::date($t->filed_at ?? now())] + self::receipt($t->receipt_number, $t->paid_at);
    }

    /** Withholdings by line of the form; rents and purchases are split by kind of supplier. */
    private static function withholdingLines(TaxDeclaration $t): array
    {
        $from = Carbon::parse($t->period.'-01');
        $payments = Payment::with('supplier')->where('direction', Payment::DIRECTION_OUT)->where('withholding_amount', '>', 0)
            ->whereBetween('payment_date', [$from->toDateString(), $from->copy()->endOfMonth()->toDateString()])->get();
        $lineOf = WithholdingRate::pluck('declaration_line', 'code');

        $out = [];
        $add = function (string $key, float $base, float $amount) use (&$out) {
            $out[$key] ??= ['base' => 0.0, 'amount' => 0.0];
            $out[$key]['base'] += $base;
            $out[$key]['amount'] += $amount;
        };
        foreach ($t->data['withholding']['lines'] ?? [] as $l) {
            $line = (string) $l['line'];
            if (! in_array($line, ['4', '17'], true)) {
                $add($line, (float) $l['base'], (float) $l['amount']);

                continue;
            }
            $rate = (float) $l['rate'];
            $legal = $payments->filter(fn ($p) => (string) ($lineOf[$p->withholding_code] ?? '') === $line
                && abs((float) $p->withholding_rate - $rate) < 0.001 && self::legalPerson($p->supplier?->tax_id));
            $amount = min((float) $l['amount'], (float) $legal->sum('withholding_amount'));
            $base = min((float) $l['base'], (float) $legal->sum('amount') + (float) $legal->sum('withholding_amount'));
            [$one, $other] = match (true) {
                $line === '4' => ['4.res.legal', '4.res.phys'],
                abs($rate - 1) < 0.001 => ['17.is20', '17.is20'],
                abs($rate - 0.5) < 0.001 => ['17.is10', '17.individual'],
                default => ['17.other', '17.other'],
            };
            $add($one, $base, $amount);
            $add($other, (float) $l['base'] - $base, (float) $l['amount'] - $amount);
        }

        return $out;
    }

    private static function vat(array $vat): array
    {
        $v = [];
        $others = ['o1', 'o2', 'o3'];
        $zero = 0.0;
        foreach ($vat['turnover_by_rate'] ?? [] as $r) {
            $rate = (float) $r['rate'];
            if ($rate < 0.001) {
                $zero += (float) $r['base'];

                continue;
            }
            $key = in_array($rate, [7.0, 13.0, 19.0], true) ? (string) (int) $rate : array_shift($others);
            if ($key) {
                $v["vat.{$key}.base"] = self::money($r['base']);
                $v["vat.{$key}.due"] = self::money($r['vat']);
            }
        }
        $local = collect($vat['purchases_by_rate'] ?? []);
        $v['pur.local.base'] = self::money($local->sum('base') + ($vat['financing']['base'] ?? 0));
        $v['pur.local.vat'] = self::money($local->sum('vat') + ($vat['financing']['vat'] ?? 0));
        $v['pur.imported.base'] = self::money($vat['imports']['base'] ?? 0);
        $v['pur.imported.vat'] = self::money($vat['imports']['vat'] ?? 0);
        $v['pur.withheld.vat'] = self::money($vat['vat_withheld'] ?? 0);
        $v['adj.cancel'] = self::money($vat['credit_notes_vat'] ?? 0);
        $v['adj.other'] = self::money($vat['vat_adjustments'] ?? 0);
        $rest = (float) $vat['collected'] - (float) $vat['deductible'];
        $v['vat.due'] = self::money($vat['collected']);
        $v['vat.deductible'] = self::money($vat['deductible']);
        $v['vat.rest'] = self::money(abs($rest));
        $v['vat.sign'] = self::sign($rest);
        $v['vat.carried'] = self::money($vat['credit_carried'] ?? 0);
        $final = (float) $vat['due'] - (float) $vat['credit_out'];
        $v['vat.final'] = self::money(abs($final));
        $v['vat.sign2'] = self::sign($final);
        $suspended = (float) ($vat['suspension']['base'] ?? 0);
        $v['suspended.base'] = self::money($suspended);
        $v['suspended.vat'] = self::money($vat['suspension']['suspended_vat'] ?? 0);
        // Sales at 0 % are the suspended ones and the exempt ones.
        $v['exempt'] = self::money(max(0, $zero - $suspended));

        return $v;
    }

    // ------------------------------------------------------- acompte provisionnel

    public static function installment(ProvisionalInstallment $i): array
    {
        $return = CorporateTaxReturn::where('fiscal_year', $i->base_year)->first();
        $base = $return->data['taxable_result'] ?? null;
        $due = (float) $i->amount;
        $withheld = min($due, (float) $i->withholdings_imputed);
        $firm = self::company();

        return $firm + [
            'code' => '0', 'number' => (string) $i->number, 'year' => (string) $i->fiscal_year,
            'register' => preg_replace('/\W/', '', (string) CompanyProfile::current()->trade_register),
            'base' => self::money($base), 'base2' => self::money($base),
            'sign' => $base === null ? '' : 'ر', 'sign2' => $base === null ? '' : 'ر',
            'tax' => self::money($i->base_tax), 'due' => self::money($due),
            'withholdings' => self::money($withheld),
            'rest' => self::money($due - $withheld), 'rest.sign' => self::sign($due - $withheld),
            'total' => self::money($due - $withheld, true),
            'date' => self::date($i->paid_at ?? now()),
        ] + self::receipt($i->receipt_number, $i->paid_at);
    }

    // ------------------------------------------------------- impôt sur les sociétés

    public static function corporateTax(CorporateTaxReturn $r): array
    {
        $d = $r->data;
        $rate = (string) (int) round((float) $d['rate']);
        $gain = fn ($n) => (float) $n < 0 ? 'خ' : 'ر';
        $v = self::company() + [
            'code' => '0', 'year' => (string) $r->fiscal_year, 'final' => 'X', 'x.is' => 'X',
            'open.day' => '01', 'open.month' => '01', 'open.year' => (string) $r->fiscal_year,
            'close.day' => '31', 'close.month' => '12', 'close.year' => (string) $r->fiscal_year,
            'accounting' => self::money(abs($d['accounting_result'])), 'accounting.sign' => $gain($d['accounting_result']),
            'fiscal' => self::money(abs($d['fiscal_result'])), 'fiscal.sign' => $gain($d['fiscal_result']),
            'turnover_ttc' => self::money($d['turnover_ttc']),
        ];
        foreach (['profit' => max(0, $d['fiscal_result']), 'net' => $d['taxable_result'], 'turnover' => $d['turnover_ttc'],
            'minbase' => $d['turnover_ttc'], 'tax' => $d['corporate_tax'], 'minimum' => $d['minimum_tax']] as $row => $amount) {
            $v["{$row}.{$rate}"] = $v["{$row}.all"] = self::money($amount);
        }

        $paid = ProvisionalInstallment::where('fiscal_year', $r->fiscal_year)->get()->keyBy('number');
        foreach (array_values($d['installments'] ?? []) as $n => $i) {
            $v["ap.{$n}.date"] = self::date($i['paid_at'] ?? null);
            $v["ap.{$n}.number"] = $paid[$i['number']]->receipt_number ?? '';
            $v["ap.{$n}.recette"] = $v['recette'];
            $v["ap.{$n}.amount"] = self::money($i['amount']);
        }
        $v['ap.total'] = $v['installments'] = self::money($d['installments_paid'] ?? 0);
        $v['tax'] = self::money($d['tax_due']);
        $v['withholdings'] = self::money($d['withholdings'] ?? 0);
        $v['result'] = self::money(abs($d['balance']));
        $v['result.sign'] = self::dueSign($d['balance']);
        $v['css.base'] = self::money($d['taxable_result']);
        $v['css.due'] = $v['css.result'] = self::money($d['css']);
        $v['css.sign'] = self::dueSign($d['css']);
        $v['pay.is.sign'] = $v['pay.is.sign2'] = $v['result.sign'];
        foreach (['is' => $d['balance'], 'css' => $d['css'], 'total' => $d['to_pay']] as $row => $amount) {
            // Due, then due after deductions; the last column is what is paid now.
            $v["pay.{$row}.principal"] = $v["pay.{$row}.due"] = self::money(abs($amount));
            $v["pay.{$row}.total"] = self::money(max(0, $amount));
        }

        return $v + ['date' => self::date($r->filed_at ?? now())];
    }

    // ------------------------------------------------------- certificats

    public static function withholdingCertificate(Payment $p): array
    {
        $firm = self::company();
        $label = WithholdingRate::where('code', $p->withholding_code)->value('label') ?? 'Retenue à la source';
        $gross = (float) $p->amount + (float) $p->withholding_amount;
        $supplier = $p->supplier;
        $v = [
            'signer' => $firm['name'], 'on' => self::date($p->payment_date), 'period' => $p->payment_date?->format('m/Y'),
            'payer' => $firm['name'], 'payer_address' => $firm['address'],
            'p.matricule' => $firm['matricule'], 'p.vat_code' => $firm['vat_code'], 'p.category' => $firm['category'],
            'p.branch' => CompanyProfile::current()->establishment_code,
            'row.0.kind' => PrintLang::dictionary()[$label] ?? $label,
            'row.0.base' => self::money($gross), 'row.0.amount' => self::money($p->withholding_amount),
            'row.0.rate' => rtrim(rtrim(number_format((float) $p->withholding_rate, 2, ',', ''), '0'), ',').'%',
            'total.0.base' => self::money($gross), 'total.0.amount' => self::money($p->withholding_amount),
            'name' => $supplier?->name, 'address' => $supplier?->address,
            'place' => $firm['place'], 'date' => self::date($p->payment_date),
        ];
        foreach (self::identity($supplier?->tax_id) as $k => $value) {
            $v["b.{$k}"] = $value;
        }
        // Without a matricule fiscal the supplier is identified by a national identity card.
        if (preg_match('/^\d{8}$/', trim((string) $supplier?->tax_id))) {
            $v['b.matricule'] = '';
            $v['b.cin'] = trim($supplier->tax_id);
        }

        return $v;
    }

    /** @param  array  $row  the employee's line of annex I */
    public static function salaryCertificate(int $year, array $row, Employee $e): array
    {
        $firm = self::company();

        return [
            'year' => (string) $year, 'who' => $firm['name'], 'employer' => $firm['name'], 'employer_address' => $firm['address'],
            'matricule' => $firm['matricule'], 'vat_code' => $firm['vat_code'], 'category' => $firm['category'],
            'branch' => CompanyProfile::current()->establishment_code,
            'name' => $row['name'], 'address' => $row['address'], 'job' => $row['job'], 'cin' => $row['cin'],
            ($e->social_fund === 'cnrps' ? 'cnrps' : 'cnss') => $e->cnss_number, 'status' => (string) $row['marital_status'], 'children' => (string) $row['children'],
            'period' => self::date($row['start']).' - '.self::date($row['end']),
            'm.taxable' => self::money($row['taxable']), 'm.gross' => self::money($row['taxable']),
            'm.withheld' => self::money($row['irpp']), 'm.net' => self::money($row['net']),
            'place' => $firm['place'], 'date' => self::date(now()),
        ];
    }

    // ------------------------------------------------------- déclaration de l'employeur

    /** The summary and annexes I and II, on as many sheets as there are lines. */
    public static function employer(int $year): array
    {
        $d = EmployerDeclarationService::compute($year);
        $firm = self::company();
        $front = $firm + ['code' => '0', 'year' => (string) $year, 'it.yes' => 'X',
            'x.annex1' => $d['annex1'] ? 'X' : '', 'x.annex2' => $d['annex2'] ? 'X' : ''];
        foreach ($d['summary'] as $n => $s) {
            $front["l.{$n}.base"] = self::money($s['base']);
            $front["l.{$n}.amount"] = self::money($s['amount']);
        }
        // Line 1 also covers the CSS withheld on salaries on its own line.
        $front['l.3.base'] = $d['summary'][3]['amount'] > 0 ? self::money($d['summary'][1]['base']) : '';
        $front['total.base'] = self::money(array_sum(array_column($d['summary'], 'base')));
        $front['total.amount'] = self::money($d['total_withholdings'], true);
        $sheets = [[1, $front], [2, $front], [3, $front]];

        $right = fn (int $n) => str_pad((string) $n, 6, ' ', STR_PAD_LEFT);
        foreach ([1 => $d['annex1'], 2 => $d['annex2']] as $annex => $rows) {
            if (! $rows) {
                continue;
            }
            $parts = array_chunk($rows, self::ANNEX_ROWS);
            $head = ['name' => $firm['name'], 'matricule' => $firm['matricule'], 'vat_code' => $firm['vat_code'], 'category' => $firm['category'],
                'count' => $right(count($rows)), 'pages' => $right(count($parts) * 2)];
            $sheets[] = [$annex === 1 ? 4 : 7, collect($head)->mapWithKeys(fn ($v, $k) => ["h{$annex}.{$k}" => $v])->all()];
            $totals = [];
            foreach ($parts as $p => $part) {
                $who = $sums = [];
                foreach ($part as $i => $r) {
                    [$left, $amounts] = $annex === 1 ? self::employeeLine($r) : self::supplierLine($r);
                    $left['n'] = (string) ($p * self::ANNEX_ROWS + $i + 1);
                    foreach ($left as $k => $value) {
                        $who["a{$annex}.{$i}.{$k}"] = $value;
                    }
                    foreach ($amounts as $k => $value) {
                        $sums["b{$annex}.{$i}.{$k}"] = is_string($value) ? $value : self::money($value);
                        if (! is_string($value)) {
                            $totals[$k] = ($totals[$k] ?? 0) + $value;
                        }
                    }
                }
                if ($p === count($parts) - 1) {
                    foreach ($totals as $k => $value) {
                        $sums["b{$annex}.".self::ANNEX_ROWS.".{$k}"] = self::money($value);
                    }
                }
                $sheets[] = [$annex === 1 ? 5 : 8, $who];
                $sheets[] = [$annex === 1 ? 6 : 9, $sums];
            }
        }

        return $sheets;
    }

    private static function employeeLine(array $r): array
    {
        return [
            ['type' => (string) $r['id_type'], 'id' => $r['cin'], 'name' => $r['name'], 'job' => $r['job'], 'address' => $r['address'],
                'status' => (string) $r['marital_status'], 'children' => (string) $r['children'],
                'start' => Carbon::parse($r['start'])->format('d/m/y'), 'end' => Carbon::parse($r['end'])->format('d/m/y')],
            ['taxable' => (float) $r['taxable'], 'gross' => (float) $r['taxable'], 'withheld' => (float) $r['irpp'],
                'css' => (float) $r['css'], 'net' => (float) $r['net']],
        ];
    }

    private static function supplierLine(array $r): array
    {
        $cin = (bool) preg_match('/^\d{8}$/', trim($r['tax_id']));
        $amounts = ['withheld' => (float) $r['withholding'], 'net' => (float) $r['net']];
        if ($r['hotel'] > 0) {
            $amounts['hotel'] = (float) $r['hotel'];
        } elseif ($r['type'] === 1) {
            $amounts['fees_real'] = (float) $r['fees_real'];
            $amounts['fees_flat'] = (float) $r['gross'] - (float) $r['fees_real'];
        } else {
            $amounts += ['code' => '3', 'gross' => (float) $r['gross']];   // 3 = rents
        }

        return [['type' => $cin ? '2' : '1', 'id' => $r['tax_id'], 'name' => $r['name'], 'address' => $r['address']], $amounts];
    }
}
