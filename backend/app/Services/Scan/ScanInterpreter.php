<?php

namespace App\Services\Scan;

use App\Models\BankAccount;
use App\Models\CompanyProfile;
use App\Models\DocumentScan;
use App\Models\FiscalYear;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\VendorBill;
use App\Services\TaxDeclarationService;

/**
 * Puts the two readings of a paper together (the model's and the printed
 * text's), links it to what the ERP already knows, and lists every reason why
 * it should not be booked without someone looking at it.
 *
 * No issue = both readings agree and the paper is booked automatically.
 */
class ScanInterpreter
{
    /** Papers that are never an expense or a payment of their own. */
    public const NOT_BOOKABLE = ['credit_note', 'quote', 'delivery_note'];

    public const KINDS = ['invoice', 'utility_bill', 'receipt', 'till_ticket', 'tax_receipt', 'bank_document',
        'credit_note', 'quote', 'delivery_note', 'other'];

    private const VAT_RATES = [7.0, 13.0, 19.0];

    /** Agreement of two printed amounts: a few millimes of rounding. */
    public const TOL = 0.02;

    /**
     * @param  array{text?:string,text_source?:?string,ai?:?array}  $reading
     * @return array{data:array<string,mixed>, issues:string[]}
     */
    public static function interpret(array $reading): array
    {
        $rules = TextReader::read((string) ($reading['text'] ?? ''));
        $ai = is_array($reading['ai'] ?? null) ? self::rescale($reading['ai'], $rules['amounts']) : null;
        $company = CompanyProfile::current();
        $issues = [];
        $str = fn (string $k) => is_string($ai[$k] ?? null) && trim($ai[$k]) !== '' ? mb_substr(trim($ai[$k]), 0, 160) : null;

        // ---- what it is ----
        $kind = in_array($ai['kind'] ?? null, self::KINDS, true) ? $ai['kind'] : null;
        if (in_array($rules['kind'], self::NOT_BOOKABLE, true) || $kind === null || $kind === 'other') {
            $kind = $rules['kind'] ?? $kind ?? 'other';
        }
        if ($kind === 'invoice' && $rules['kind'] === 'utility_bill') {
            $kind = 'utility_bill';
        }
        if (in_array($kind, self::NOT_BOOKABLE, true)) {
            $issues[] = 'not_bookable';
        } elseif (in_array($kind, ['tax_receipt', 'bank_document'], true)) {
            $issues[] = 'own_page';
        } elseif ($kind === 'other') {
            $issues[] = 'kind_unsure';
        }

        // ---- who issued it ----
        [$issuer, $taxId, $supplier] = self::issuer($rules, $str('issuer_name'), $str('issuer_tax_id'), $company, $issues);

        // ---- how much ----
        $total = self::total($rules, $ai, ($reading['text_source'] ?? '') === 'pdf', $issues);
        if ($rules['foreign'] || ! in_array(strtoupper($str('currency') ?? 'TND'), ['TND', 'DT', 'DINAR', 'DINARS', 'D.T', 'DTN', 'TD'], true)) {
            $issues[] = 'foreign_currency';
        }
        $stamp = TextReader::amount($ai['stamp_duty'] ?? null) ?? $rules['stamps'][0] ?? 0.0;
        $stamp = $total !== null && $stamp > 0 && $stamp <= min(10, $total) && self::has($rules['amounts'], $stamp) ? $stamp : 0.0;

        // ---- what for ----
        $last = $supplier ? DocumentScan::where('supplier_id', $supplier->id)->where('status', DocumentScan::POSTED)->latest('posted_at')->first() : null;
        $learned = $last?->data['category'] ?? null;
        $category = $rules['category'] ?? $learned ?? $ai['category'] ?? null;
        if (! $learned && in_array($category, [null, 'other', 'goods'], true)) {
            $category = $rules['hint'] ?? $category; // the model is vague: the words of the paper
        }
        $goods = $category === 'goods';
        if (! isset(ScanCategory::ALL[$category]) || ($category === 'other' && ! $learned)) {
            $category = isset(ScanCategory::ALL[$category]) ? $category : null;
            if (! $goods) {
                $issues[] = 'category_unsure';
            }
        }
        $deductible = (bool) $company->vat_registered && ($learned ? (bool) ($last->data['vat_deductible'] ?? true) : ScanCategory::deductible($category));

        // ---- TVA ----
        $vat = $total !== null ? self::vat($rules, $ai, $total) : [];
        if ($vat === [] && $rules['mentions_vat'] && $deductible) {
            $issues[] = 'vat_unsure';
        }

        // ---- when ----
        $aiDate = TextReader::date($ai['date'] ?? null);
        $date = $aiDate !== null && in_array($aiDate, $rules['dates'], true)
            ? $aiDate
            : ($rules['date'] ?? $aiDate ?? (count($rules['dates']) === 1 ? $rules['dates'][0] : null));
        $today = now('Africa/Tunis')->toDateString();
        if ($date === null) {
            $issues[] = 'date_missing';
        } elseif ($date > $today || $date < now('Africa/Tunis')->subYear()->toDateString()) {
            $issues[] = 'date_odd';
        } elseif (! in_array($date, $rules['dates'], true) || ($aiDate !== null && $aiDate !== $date)) {
            $issues[] = 'date_unsure';
        }
        // A month already declared to the tax office takes nothing more: the paper goes to today's month.
        $booking = $date !== null && TaxDeclarationService::isLocked($date) ? $today : $date;
        if ($booking !== null && ($year = FiscalYear::forDate($booking)) && ! $year->acceptsPostings()) {
            $issues[] = 'year_closed';
        }

        $number = $str('document_number');
        $number = $number === null ? null : trim(preg_replace('/^\W*(facture|quittance|ticket|re[cç]u|num[ée]ro|n)\b\s*(n\b)?[\s°ºo.:#]*/iu', '', $number));
        if ($number === null || self::key($number) === '' || ! str_contains(self::key($rules['folded']), self::key($number))) {
            $number = $rules['number'];
        }

        // ---- paid or owed ----
        $aiPaid = (bool) ($ai['paid'] ?? false);
        $paid = in_array($kind, ['receipt', 'till_ticket'], true) || ($rules['paid'] && ($ai === null || $aiPaid));
        if (! $paid && ($aiPaid || $rules['paid'])) {
            $issues[] = 'paid_unsure';
        }
        $method = in_array($ai['payment_method'] ?? null, ['cash', 'card', 'bank_transfer', 'cheque'], true) ? $ai['payment_method'] : null;
        $method = $paid ? ($rules['method'] ?? $method) : null;
        $banks = in_array($method, ['card', 'bank_transfer'], true) ? BankAccount::where('is_active', true)->limit(2)->pluck('id') : collect();
        $bank = $banks->count() === 1 ? $banks[0] : null;
        if ($paid && $method === null) {
            $issues[] = 'method_missing';
        } elseif ($method === 'cheque') {
            $issues[] = 'cheque';
        } elseif (in_array($method, ['card', 'bank_transfer'], true) && ! $bank) {
            $issues[] = 'bank_missing';
        }

        $data = [
            'kind' => $kind, 'category' => $category, 'issuer_name' => $issuer, 'issuer_tax_id' => $taxId, 'supplier_id' => $supplier?->id,
            'number' => $number, 'date' => $date, 'booking_date' => $booking, 'due_date' => TextReader::date($ai['due_date'] ?? null) ?? $rules['due_date'],
            'total' => $total, 'vat_lines' => $vat, 'stamp' => $stamp, 'vat_deductible' => $deductible,
            'paid' => $paid, 'payment_method' => $method, 'bank_account_id' => $bank,
            'settles_bill_id' => null, 'purchase_order_id' => null, 'summary' => $str('summary'),
        ];
        self::link($data, $supplier, $goods, $issues);

        return ['data' => $data, 'issues' => array_values(array_unique($issues))];
    }

    /** @return array{0:?string,1:?string,2:?Supplier} */
    private static function issuer(array $rules, ?string $aiName, ?string $aiTax, CompanyProfile $company, array &$issues): array
    {
        // A matricule fiscal counts only when it is really printed on the paper.
        $mf = self::matricule($aiTax);
        $mf = $mf && str_contains($rules['digits'], $mf) ? $mf : null;
        $own = self::matricule($company->tax_id);
        $ownName = self::key((string) $company->legal_name);
        if (($mf && $own && (int) $mf === (int) $own) || ($aiName && strlen($ownName) > 4 && self::key($aiName) === $ownName)) {
            $issues[] = 'own_document';

            return [$aiName, $mf ? $aiTax : null, null];
        }

        // A known name in the header may be the customer's: the model must agree, when it is there.
        $known = $rules['issuer_name'];
        $agree = $known && ($aiName === null || str_contains(self::key($aiName), self::key($known)) || TextReader::read($aiName)['issuer_name'] === $known);
        $name = $agree ? $known : ($aiName ?? $known);

        $supplier = $mf
            ? Supplier::where('is_active', true)->where('tax_id', '!=', '')->get()->first(fn (Supplier $s) => (int) self::matricule($s->tax_id) === (int) $mf)
            : null;
        $supplier ??= $name ? self::supplierNamed($name) : null;

        if ($name === null) {
            $issues[] = 'issuer_missing';
        } elseif (! $agree) {
            // At least one real word of the name must be printed on the paper.
            $words = array_filter(preg_split('/[^a-z0-9]+/', TextReader::fold($name)),
                fn ($w) => strlen($w) >= 4 && ! in_array($w, ['societe', 'sarl', 'suarl', 'tunisie', 'tunisienne'], true));
            if ($known || ! array_filter($words, fn ($w) => str_contains($rules['folded'], $w))) {
                $issues[] = 'issuer_unsure';
            }
        }

        return [$supplier?->name ?? $name, $mf ? $aiTax : null, $supplier];
    }

    /** The digits of a matricule fiscal (1234567/A/M/000), or null. The letter tells it from a contract number. */
    private static function matricule(?string $s): ?string
    {
        return preg_match('/(\d{6,8})\W?[a-z]/i', str_replace(' ', '', (string) $s), $m) ? $m[1] : null;
    }

    /**
     * The model sometimes takes 536,500 for a thousands separator and answers
     * 536500.000. When only the thousandth is printed on the paper, that is it.
     */
    private static function rescale(array $ai, array $printed): array
    {
        $fix = function ($v) use ($printed) {
            $a = TextReader::amount($v);

            return $a !== null && $a >= 1000 && ! self::has($printed, $a) && self::has($printed, $a / 1000) ? $a / 1000 : $v;
        };
        foreach (['total', 'net_before_tax', 'stamp_duty'] as $k) {
            $ai[$k] = $fix($ai[$k] ?? null);
        }
        $ai['vat'] = array_map(fn ($r) => is_array($r) ? ['base' => $fix($r['base'] ?? null), 'amount' => $fix($r['amount'] ?? null)] + $r : $r, is_array($ai['vat'] ?? null) ? $ai['vat'] : []);

        return $ai;
    }

    public static function supplierNamed(string $name): ?Supplier
    {
        $key = self::key($name);

        return $key === '' ? null : Supplier::where('is_active', true)->get()->first(fn (Supplier $s) => self::key($s->name) === $key);
    }

    /** Letters and digits only, without accents or legal form. */
    public static function key(string $s): string
    {
        return preg_replace('/[^a-z0-9]/', '', preg_replace('/\b(s\.?a\.?r\.?l|s\.?u\.?a\.?r\.?l|s\.?a|ste|societe)\b\.?/', '', TextReader::fold($s)));
    }

    /** The total to book: certain when two independent sources give the same one. */
    private static function total(array $rules, ?array $ai, bool $exactText, array &$issues): ?float
    {
        $read = TextReader::amount($ai['total'] ?? null);
        $candidates = array_values(array_filter([$read, ...$rules['totals']], fn ($t) => $t !== null && $t > 0));
        if ($candidates === []) {
            $issues[] = 'total_missing';

            return null;
        }
        $adds = fn (float $t) => self::vat($rules, $ai, $t, true) !== [];

        if ($read !== null && $read > 0) {
            if (self::has($rules['totals'], $read) || (self::has($rules['amounts'], $read) && $adds($read))) {
                return $read;
            }
        } elseif ($exactText || $adds($candidates[0])) {
            return $candidates[0]; // the model is off: exact text, or figures that add up
        }
        $issues[] = 'total_unsure';

        return $candidates[0];
    }

    /**
     * TVA rows that hold together: known rate, amount = base × rate, printed on
     * the paper, and all of it fits in the total. Otherwise none.
     * With $proof the rows and the timbre must account for the whole total.
     */
    private static function vat(array $rules, ?array $ai, float $total, bool $proof = false): array
    {
        $net = TextReader::amount($ai['net_before_tax'] ?? null) ?? $rules['nets'][0] ?? null;
        $fromAi = array_map(fn ($r) => is_array($r) ? [
            'rate' => (float) str_replace(',', '.', preg_replace('/[^\d.,]/', '', (string) ($r['rate'] ?? ''))),
            'base' => TextReader::amount($r['base'] ?? null), 'amount' => TextReader::amount($r['amount'] ?? null),
        ] : ['rate' => 0.0, 'base' => null, 'amount' => null], is_array($ai['vat'] ?? null) ? $ai['vat'] : []);

        foreach ([$fromAi, $rules['vat']] as $rows) {
            $rows = array_values(array_filter($rows, fn ($r) => ($r['amount'] ?? 0) > 0));
            $out = [];
            foreach ($rows as $r) {
                if (! in_array($r['rate'], self::VAT_RATES, true) || ! self::has($rules['amounts'], $r['amount'])) {
                    continue 2;
                }
                $holds = fn (?float $base) => $base !== null && abs($base * $r['rate'] / 100 - $r['amount']) <= self::TOL;
                $base = $holds($r['base']) ? $r['base'] : (count($rows) === 1 && $holds($net) ? $net : null);
                if ($base === null) {
                    if ($r['base'] !== null) {
                        continue 2; // a printed base that does not give this TVA: something is misread
                    }
                    $base = round($r['amount'] * 100 / $r['rate'], 3);
                }
                $out[] = ['rate' => $r['rate'], 'base' => $base, 'vat' => $r['amount']];
            }
            $rest = round($total - array_sum(array_column($out, 'base')) - array_sum(array_column($out, 'vat')), 3);
            if ($out === [] || $rest < -self::TOL) {
                continue;
            }
            if ($proof && ! array_filter([0.0, ...$rules['stamps'], TextReader::amount($ai['stamp_duty'] ?? null) ?? 0.0], fn ($s) => abs($s - $rest) <= self::TOL)) {
                continue;
            }

            return $out;
        }

        return [];
    }

    /** What the ERP already has: the same paper, an unpaid bill, a received order. */
    private static function link(array &$data, ?Supplier $supplier, bool $goods, array &$issues): void
    {
        if (! $supplier || $data['total'] === null) {
            if ($goods) {
                $issues[] = 'goods';
            }

            return;
        }
        $total = (float) $data['total'];
        $bills = VendorBill::where('supplier_id', $supplier->id)->where('status', '!=', VendorBill::STATUS_CANCELLED)->where('currency_code', '')->get();
        $sameNumber = $bills->filter(fn ($b) => $data['number'] && self::key((string) $b->supplier_ref) === self::key($data['number']));

        if ($data['paid']) {
            $open = $bills->filter(fn ($b) => $b->isPayable() && abs(self::remaining($b) - $total) <= self::TOL);
            $match = $open->first(fn ($b) => $sameNumber->contains('id', $b->id)) ?? ($open->count() === 1 ? $open->first() : null);
            if ($match) {
                $data['settles_bill_id'] = $match->id;
                // The expense and its TVA are already in the books with that bill.
                $issues = array_values(array_diff($issues, ['category_unsure', 'vat_unsure']));

                return;
            }
            if ($open->count() > 1) {
                $issues[] = 'bill_ambiguous';

                return;
            }
        }
        if (self::duplicate($supplier->id, $data)) {
            $issues[] = 'duplicate';
        } elseif ($sameNumber->isNotEmpty() && $data['kind'] !== 'utility_bill') {
            $issues[] = 'number_seen';
        }

        // Goods already received: their cost is in the books, only the bill is missing.
        $orders = self::ordersWaiting($supplier->id);
        $fits = $orders->filter(fn ($po) => abs(self::received($po) + (float) $data['stamp'] - $total) <= self::TOL);
        if ($fits->count() === 1) {
            $data['purchase_order_id'] = $fits->first()->id;
            $issues = array_values(array_diff($issues, ['category_unsure', 'vat_unsure']));
        } elseif ($orders->isNotEmpty()) {
            $issues[] = 'purchase_order';
        } elseif ($goods) {
            $issues[] = 'goods';
        }
    }

    /** The same paper already recorded: same number and total, or same date and total when it has no number. */
    public static function duplicate(int $supplierId, array $d): ?VendorBill
    {
        return VendorBill::where('supplier_id', $supplierId)->where('status', '!=', VendorBill::STATUS_CANCELLED)->get()
            ->first(function (VendorBill $b) use ($d) {
                if (abs((float) $b->total_amount - (float) $d['total']) > self::TOL) {
                    return false;
                }
                $number = $d['number'] ?? null;
                if ($number && $b->supplier_ref !== '') {
                    return self::key($b->supplier_ref) === self::key($number);
                }
                $paper = DocumentScan::where('vendor_bill_id', $b->id)->where('created_bill', true)->first();

                return ($paper?->data['date'] ?? $b->bill_date?->format('Y-m-d')) === $d['date'];
            });
    }

    /** @return \Illuminate\Support\Collection<int,PurchaseOrder> received orders without their bill */
    public static function ordersWaiting(int $supplierId)
    {
        return PurchaseOrder::with('lines')->where('supplier_id', $supplierId)
            ->whereIn('status', [PurchaseOrder::STATUS_RECEIVED, PurchaseOrder::STATUS_PARTIAL])
            ->whereNotIn('id', VendorBill::whereNotNull('purchase_order_id')->where('status', '!=', VendorBill::STATUS_CANCELLED)->select('purchase_order_id'))
            ->get();
    }

    public static function received(PurchaseOrder $po): float
    {
        return round($po->lines->sum(fn ($l) => (float) $l->received_qty * (float) $l->unit_price), 3);
    }

    /** What is left to pay on a bill in dinars. */
    public static function remaining(VendorBill $bill): float
    {
        $paid = Payment::where('reference_type', 'vendor_bill')->where('reference_id', $bill->id)->get()
            ->sum(fn (Payment $p) => (float) $p->amount + (float) $p->withholding_amount - (float) $p->exchange_difference);

        return round((float) $bill->total_amount - $paid, 3);
    }

    private static function has(array $amounts, float $wanted): bool
    {
        foreach ($amounts as $a) {
            if (abs($a - $wanted) < 0.0015) {
                return true;
            }
        }

        return false;
    }
}
