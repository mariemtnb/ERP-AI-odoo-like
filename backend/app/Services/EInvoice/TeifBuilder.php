<?php

namespace App\Services\EInvoice;

use App\Models\CompanyProfile;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Invoice;
use App\Support\FrenchAmount;
use App\Support\Money;
use Carbon\Carbon;
use DOMDocument;
use DOMElement;

/**
 * Builds the TEIF XML of an invoice (I-11) or an avoir (I-12), following TTN's
 * "Guide d'implémentation TEIF v2.0" and its XSD. ERP prices include TVA; TEIF
 * wants them HT, so every amount here is split at the line's own rate.
 */
class TeifBuilder
{
    private DOMDocument $doc;

    public static function forInvoice(Invoice $invoice): string
    {
        $sale = $invoice->sale->loadMissing(['lines.product', 'customer']);
        $terms = $sale->customer->payment_terms_days ?? CompanyProfile::current()->default_payment_terms_days ?? 0;

        return (new self)->build([
            'number' => $invoice->number, 'code' => 'I-11', 'label' => 'Facture',
            'date' => $invoice->issued_at, 'due' => $invoice->issued_at->copy()->addDays((int) $terms),
            'customer' => $sale->customer, 'stamp' => (float) $sale->stamp_duty, 'reference' => null,
            'lines' => $sale->lines->map(fn ($l) => self::line($l, (float) $l->discount_pct))->all(),
        ]);
    }

    public static function forCreditNote(CreditNote $note): string
    {
        $note->loadMissing(['lines.product', 'customer', 'sale.invoice']);

        return (new self)->build([
            'number' => $note->number, 'code' => 'I-12', 'label' => "Facture d'avoir",
            'date' => $note->created_at ?? now(), 'due' => null,
            'customer' => $note->customer, 'stamp' => 0.0, 'reference' => $note->sale->invoice,
            'lines' => $note->lines->map(fn ($l) => self::line($l, 0.0))->all(),
        ]);
    }

    private static function line($l, float $discount): array
    {
        $rate = (float) $l->tax_rate;
        $vat = $l->vatAmount();
        // FODEC and droit de consommation sit between HT and the TVA base.
        $f = method_exists($l, 'fodecAmount') ? (float) $l->fodec_rate : 0.0;
        $d = method_exists($l, 'dutyAmount') ? (float) $l->duty_rate : 0.0;
        $net = method_exists($l, 'htAmount') ? $l->htAmount() : round($l->subtotal() - $vat, Money::SCALE);

        return ['sku' => $l->product?->sku ?: (string) $l->product_id, 'name' => $l->product?->name ?? '', 'unit' => $l->product?->unit ?: 'unit',
            'qty' => (float) $l->quantity, 'rate' => $rate, 'discount' => $discount,
            'unit_net' => (float) $l->unit_price / (1 + $rate / 100) / (1 + $f / 100 + $d / 100), 'vat' => $vat, 'net' => $net,
            'fodec_rate' => $f, 'fodec' => $f > 0 ? $l->fodecAmount() : 0.0, 'duty_rate' => $d, 'duty' => $d > 0 ? $l->dutyAmount() : 0.0];
    }

    /** Matricule fiscal as TEIF wants it: no separators, upper case (1234567AAM000). */
    public static function normaliseId(?string $id): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $id));
    }

    /** @return array{0:string,1:string} [type, value] — type '' when the identifier is not usable */
    public static function customerId(Customer $c): array
    {
        $id = self::normaliseId($c->tax_id);
        $type = match (true) {
            strtoupper($c->country ?: 'TN') !== 'TN' => preg_match('/^[A-Z0-9]{1,30}$/', $id) ? 'I-04' : '',
            TeifValidator::isMatricule($id) => 'I-01',
            (bool) preg_match('/^\d{8}$/', $id) => 'I-02',
            (bool) preg_match('/^\d{9}$/', $id) => 'I-03',
            default => '',
        };

        return [$type, $id];
    }

    private function build(array $d): string
    {
        $company = CompanyProfile::current();
        $seller = self::normaliseId($company->fullTaxId());
        [$buyerType, $buyer] = self::customerId($d['customer']);

        $this->doc = new DOMDocument('1.0', 'UTF-8');
        $root = $this->doc->appendChild($this->doc->createElement('TEIF'));
        $root->setAttribute('controlingAgency', 'TTN');
        $root->setAttribute('version', (string) config('services.elfatoora.teif_version', '1.8.8'));

        $header = $this->el($root, 'InvoiceHeader');
        $this->el($header, 'MessageSenderIdentifier', $seller, ['type' => 'I-01']);
        $this->el($header, 'MessageRecieverIdentifier', $buyer, ['type' => $buyerType]);

        $body = $this->el($root, 'InvoiceBody');
        $bgm = $this->el($body, 'Bgm');
        $this->el($bgm, 'DocumentIdentifier', $d['number']);
        $this->el($bgm, 'DocumentType', $d['label'], ['code' => $d['code']]);
        if ($d['reference']) {
            $ref = $this->el($this->el($bgm, 'DocumentReferences'), 'DocumentReference');
            $this->el($ref, 'Reference', $d['reference']->number, ['refID' => 'I-89']);
            $this->date($this->el($ref, 'ReferenceDate'), $d['reference']->issued_at, 'I-31');
        }
        $dtm = $this->el($body, 'Dtm');
        $this->date($dtm, $d['date'], 'I-31');
        if ($d['due']) {
            $this->date($dtm, $d['due'], 'I-32');
        }

        $partners = $this->el($body, 'PartnerSection');
        $this->partner($partners, 'I-62', 'I-01', $seller, (string) ($company->legal_name ?: $company->trade_name), (string) $company->address,
            (string) $company->city, (string) $company->postal_code, $company->country ?: 'TN', (string) $company->phone, (string) $company->email,
            (string) $company->trade_register);
        $c = $d['customer'];
        $this->partner($partners, 'I-64', $buyerType, $buyer, $c->name, (string) $c->address, '', '', $c->country ?: 'TN', (string) $c->phone, (string) $c->email);

        $section = $this->el($body, 'LinSection');
        $byRate = [];
        $other = ['fodec' => [], 'duty' => []];
        foreach ($d['lines'] as $i => $l) {
            $this->invoiceLine($section, $i + 1, $l);
            $key = self::rate($l['rate']);
            $byRate[$key] ??= ['base' => 0.0, 'vat' => 0.0];
            $byRate[$key]['base'] += $l['net'] + $l['fodec'] + $l['duty'];   // the TVA base includes FODEC and DC
            $byRate[$key]['vat'] += $l['vat'];
            foreach (['fodec', 'duty'] as $t) {
                if ($l[$t] > 0) {
                    $other[$t][(string) $l["{$t}_rate"]] ??= ['base' => 0.0, 'amount' => 0.0];
                    $other[$t][(string) $l["{$t}_rate"]]['base'] += $l['net'];
                    $other[$t][(string) $l["{$t}_rate"]]['amount'] += $l[$t];
                }
            }
        }
        $net = array_sum(array_column($d['lines'], 'net'));
        $vat = array_sum(array_column($byRate, 'vat'));
        $others = array_sum(array_column($d['lines'], 'fodec')) + array_sum(array_column($d['lines'], 'duty'));
        $total = $net + $others + $vat + $d['stamp'];

        $moa = $this->el($body, 'InvoiceMoa');
        $this->amount($this->el($moa, 'AmountDetails'), 'I-180', $total, mb_strtoupper(FrenchAmount::dinars($total)));
        $this->amount($this->el($moa, 'AmountDetails'), 'I-176', $net);
        $this->amount($this->el($moa, 'AmountDetails'), 'I-182', $net + $others);
        $this->amount($this->el($moa, 'AmountDetails'), 'I-181', $vat + $others);

        $taxes = $this->el($body, 'InvoiceTax');
        if ($d['stamp'] > 0) {
            $det = $this->el($taxes, 'InvoiceTaxDetails');
            $this->tax($this->el($det, 'Tax'), 'I-1601', 'droit de timbre', '0');
            $this->amount($this->el($det, 'AmountDetails'), 'I-178', $d['stamp']);
        }
        foreach (['duty' => ['I-161', 'droit de consommation'], 'fodec' => ['I-162', 'FODEC']] as $t => [$code, $name]) {
            foreach ($other[$t] as $rate => $row) {
                $det = $this->el($taxes, 'InvoiceTaxDetails');
                $this->tax($this->el($det, 'Tax'), $code, $name, self::rate((float) $rate));
                $this->amount($this->el($det, 'AmountDetails'), 'I-177', $row['base']);
                $this->amount($this->el($det, 'AmountDetails'), 'I-178', $row['amount']);
            }
        }
        ksort($byRate, SORT_NUMERIC);
        foreach ($byRate as $rate => $row) {
            $det = $this->el($taxes, 'InvoiceTaxDetails');
            $this->tax($this->el($det, 'Tax'), 'I-1602', 'TVA', (string) $rate);
            $this->amount($this->el($det, 'AmountDetails'), 'I-177', $row['base']);
            $this->amount($this->el($det, 'AmountDetails'), 'I-178', $row['vat']);
        }

        return $this->doc->saveXML();
    }

    private function invoiceLine(DOMElement $section, int $n, array $l): void
    {
        $lin = $this->el($section, 'Lin');
        $this->el($lin, 'ItemIdentifier', (string) $n);
        $imd = $this->el($lin, 'LinImd', null, ['lang' => 'fr']);
        $this->el($imd, 'ItemCode', mb_substr($l['sku'], 0, 35));
        $this->el($imd, 'ItemDescription', mb_substr($l['name'], 0, 500));
        $qty = rtrim(rtrim(number_format($l['qty'], 3, '.', ''), '0'), '.');
        $this->el($this->el($lin, 'LinQty'), 'Quantity', $qty, ['measurementUnit' => mb_substr(mb_strtoupper($l['unit']), 0, 8)]);
        $this->tax($this->el($lin, 'LinTax'), 'I-1602', 'TVA', self::rate($l['rate']));
        if ($l['discount'] > 0) {
            $alc = $this->el($lin, 'LinAlc');
            $this->el($this->el($alc, 'Alc', null, ['allowanceCode' => 'I-151']), 'SpecialServices', 'Remise', ['lang' => 'fr']);
            $pcd = $this->el($alc, 'Pcd');
            $this->el($pcd, 'Percentage', self::rate($l['discount']));
            $this->el($pcd, 'PercentageBasis', number_format($l['qty'] * $l['unit_net'], Money::SCALE, '.', ''));
        }
        $moa = $this->el($lin, 'LinMoa');
        $this->amount($this->el($moa, 'MoaDetails'), 'I-183', $l['unit_net']);
        $this->amount($this->el($moa, 'MoaDetails'), 'I-171', $l['net']);
    }

    private function partner(DOMElement $parent, string $role, string $idType, string $id, string $name, string $address, string $city, string $postal,
        string $country, string $phone, string $email, string $register = ''): void
    {
        $p = $this->el($parent, 'PartnerDetails', null, ['functionCode' => $role]);
        $nad = $this->el($p, 'Nad');
        $this->el($nad, 'PartnerIdentifier', $id, ['type' => $idType]);
        $this->el($nad, 'PartnerName', mb_substr($name, 0, 200), ['nameType' => 'Qualification']);
        $adr = $this->el($nad, 'PartnerAdresses', null, ['lang' => 'fr']);
        $this->el($adr, 'AdressDescription', mb_substr($address, 0, 500));
        if ($city !== '') {
            $this->el($adr, 'CityName', mb_substr($city, 0, 35));
        }
        if ($postal !== '') {
            $this->el($adr, 'PostalCode', mb_substr($postal, 0, 17));
        }
        $this->el($adr, 'Country', strtoupper(mb_substr($country, 0, 2)), ['codeList' => 'ISO_3166-1']);
        if ($register !== '') {
            $this->el($this->el($p, 'RffSection'), 'Reference', mb_substr($register, 0, 200), ['refID' => 'I-815']);
        }
        foreach (['I-101' => $phone, 'I-103' => $email] as $means => $value) {
            if ($value === '') {
                continue;
            }
            $cta = $this->el($p, 'CtaSection');
            $contact = $this->el($cta, 'Contact', null, ['functionCode' => 'I-94']);
            $this->el($contact, 'ContactIdentifier', mb_substr($id, 0, 17));
            $this->el($contact, 'ContactName', mb_substr($name, 0, 200));
            $com = $this->el($cta, 'Communication');
            $this->el($com, 'ComMeansType', $means);
            $this->el($com, 'ComAdress', mb_substr($value, 0, 500));
        }
    }

    private function tax(DOMElement $parent, string $code, string $name, string $rate): void
    {
        $this->el($parent, 'TaxTypeName', $name, ['code' => $code]);
        $this->el($this->el($parent, 'TaxDetails'), 'TaxRate', $rate);
    }

    private function amount(DOMElement $parent, string $code, float $value, ?string $words = null): void
    {
        $moa = $this->el($parent, 'Moa', null, ['amountTypeCode' => $code, 'currencyCodeList' => 'ISO_4217']);
        $this->el($moa, 'Amount', number_format($value, Money::SCALE, '.', ''), ['currencyIdentifier' => 'TND']);
        if ($words) {
            $this->el($moa, 'AmountDescription', $words, ['lang' => 'fr']);
        }
    }

    private function date(DOMElement $parent, $date, string $code): void
    {
        $this->el($parent, 'DateText', Carbon::parse($date)->format('dmy'), ['format' => 'ddMMyy', 'functionCode' => $code]);
    }

    private static function rate(float $r): string
    {
        return rtrim(rtrim(number_format($r, 2, '.', ''), '0'), '.');
    }

    private function el(DOMElement $parent, string $name, ?string $text = null, array $attrs = []): DOMElement
    {
        $e = $this->doc->createElement($name);
        foreach ($attrs as $k => $v) {
            $e->setAttribute($k, $v);
        }
        if ($text !== null && $text !== '') {
            // Control characters are not allowed in XML.
            $e->appendChild($this->doc->createTextNode(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text)));
        }
        $parent->appendChild($e);

        return $e;
    }
}
