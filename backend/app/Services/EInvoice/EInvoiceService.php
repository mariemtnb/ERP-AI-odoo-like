<?php

namespace App\Services\EInvoice;

use App\Exceptions\InvalidTransition;
use App\Models\CompanyProfile;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\EInvoice;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * El Fatoora workflow: prepare (TEIF, checked against TTN's schema) → sign →
 * send → accepted with TTN's reference and QR code, or rejected.
 *
 * Signing and sending can both happen outside the ERP: many Tunisian
 * certificates live on a token or a phone (ID-Trust, DigiGo, Mobile ID), and
 * TTN also takes files by SFTP. So the XML can be downloaded, and the signed
 * file or TTN's answer imported back; both are verified.
 */
class EInvoiceService
{
    // ---------------- scope

    /** Must this document go through El Fatoora, under the company's settings? */
    public static function required(Invoice|CreditNote $doc): bool
    {
        $company = CompanyProfile::current();
        $scope = $company->einvoice_scope ?: 'off';
        $date = $doc instanceof Invoice ? $doc->issued_at : $doc->created_at;
        if ($scope === 'off' || ($company->einvoice_since && $date?->lt($company->einvoice_since))) {
            return false;
        }
        $customer = $doc instanceof Invoice ? $doc->sale?->customer : $doc->customer;
        if (! $customer || $customer->einvoice_mode === 'never') {
            return false;
        }
        if ($customer->einvoice_mode === 'always') {
            return true;
        }
        $inScope = match ($scope) {
            'all' => true,
            'business' => self::isBusiness($customer),
            default => false,                                        // selected: only customers marked "always"
        };
        $categories = array_map('intval', $company->einvoice_category_ids ?? []);
        if (! $inScope || ! $categories) {
            return $inScope;
        }
        $lines = $doc instanceof Invoice ? $doc->sale->lines : $doc->lines;

        return $lines->contains(fn ($l) => in_array((int) $l->product?->category_id, $categories, true));
    }

    private static function isBusiness(Customer $c): bool
    {
        return in_array(TeifBuilder::customerId($c)[0], ['I-01', 'I-04'], true);
    }

    /** What is missing before the TEIF can be built. Codes, translated by the screen. */
    public static function issues(Invoice|CreditNote $doc): array
    {
        $company = CompanyProfile::current();
        $customer = $doc instanceof Invoice ? $doc->sale?->customer : $doc->customer;
        $seller = TeifBuilder::normaliseId($company->fullTaxId());

        return array_keys(array_filter([
            'company_tax_id' => ! (TeifValidator::isMatricule($seller) && strlen($seller) === 13),
            'company_name' => blank($company->legal_name) && blank($company->trade_name),
            'company_address' => blank($company->address),
            'customer_tax_id' => ! $customer || TeifBuilder::customerId($customer)[0] === '',
            'original_invoice' => $doc instanceof CreditNote && ! $doc->sale?->invoice,
            'currency' => ($company->currency ?: 'TND') !== 'TND',
        ]));
    }

    /** Documents in scope with no e-invoice yet. */
    public static function pending(): array
    {
        $company = CompanyProfile::current();
        if (($company->einvoice_scope ?: 'off') === 'off') {
            return [];
        }
        $since = $company->einvoice_since;
        $invoices = Invoice::with(['sale.customer', 'sale.lines.product'])->whereDoesntHave('einvoice')
            ->when($since, fn ($q) => $q->where('issued_at', '>=', $since))->orderBy('id')->get();
        $notes = CreditNote::with(['sale.invoice', 'customer', 'lines.product'])->whereDoesntHave('einvoice')
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))->orderBy('id')->get();

        return $invoices->concat($notes)->filter(fn ($d) => self::required($d))->map(fn ($d) => [
            'document_type' => $d instanceof Invoice ? 'invoice' : 'credit_note', 'document_id' => $d->id, 'number' => $d->number,
            'date' => ($d instanceof Invoice ? $d->issued_at : $d->created_at)?->toDateString(),
            'customer_name' => ($d instanceof Invoice ? $d->sale->customer : $d->customer)?->name,
            'total' => (float) ($d instanceof Invoice ? $d->sale->total_amount : $d->total_amount),
            'issues' => self::issues($d),
        ])->values()->all();
    }

    // ---------------- steps

    /** Build the TEIF, or rebuild it as long as TTN does not hold it. */
    public static function prepare(Invoice|CreditNote $doc, User $user): EInvoice
    {
        $existing = $doc->einvoice()->first();
        if ($existing?->isLocked()) {
            throw new InvalidTransition('This document was already sent to El Fatoora.');
        }
        if ($issues = self::issues($doc)) {
            throw new InvalidTransition('Missing information: '.implode(', ', $issues).'.');
        }
        $xml = $doc instanceof Invoice ? TeifBuilder::forInvoice($doc) : TeifBuilder::forCreditNote($doc);
        if ($errors = TeifValidator::errors($xml)) {
            throw new InvalidTransition('The invoice does not pass TTN\'s format check: '.implode(' ', array_slice($errors, 0, 3)));
        }

        return EInvoice::updateOrCreate(
            $doc instanceof Invoice ? ['invoice_id' => $doc->id] : ['credit_note_id' => $doc->id],
            ['number' => $doc->number, 'document_type' => $doc instanceof Invoice ? 'invoice' : 'credit_note', 'status' => EInvoice::DRAFT, 'xml' => $xml,
                'signed_xml' => null, 'signer' => null, 'signed_at' => null, 'sent_at' => null, 'ttn_id' => null, 'ttn_message' => null, 'errors' => null,
                'created_by' => $user->id],
        );
    }

    /** Sign with the certificate file installed on the server. */
    public static function sign(EInvoice $e): EInvoice
    {
        if ($e->status !== EInvoice::DRAFT) {
            throw new InvalidTransition('Only a prepared invoice can be signed.');
        }
        $c = self::certificate();
        $signed = XadesSigner::sign($e->xml, $c['cert'], $c['pkey'], $c['extracerts'] ?? []);
        if ($errors = XadesSigner::verify($signed)['errors']) {
            throw new InvalidTransition(implode(' ', $errors));
        }

        return self::markSigned($e, $signed, $c['name']);
    }

    private static function markSigned(EInvoice $e, string $xml, ?string $signer): EInvoice
    {
        $e->update(['status' => EInvoice::SIGNED, 'signed_xml' => $xml, 'signer' => $signer, 'signed_at' => now(), 'ttn_message' => null, 'errors' => null]);

        return $e;
    }

    public static function send(EInvoice $e): EInvoice
    {
        // Claim it first, so two clicks cannot deposit the same invoice twice.
        $claimed = EInvoice::whereKey($e->id)->where('status', EInvoice::SIGNED)->update(['status' => EInvoice::SENT, 'sent_at' => now()]);
        if (! $claimed) {
            throw new InvalidTransition('Only a signed invoice can be sent.');
        }
        $e->refresh();
        try {
            $r = ElFatooraClient::save($e->signed_xml);
        } catch (NoAnswer $ex) {
            // It may have arrived: stay "sent" and let the status check decide.
            $e->update(['ttn_message' => $ex->getMessage()]);

            return $e;
        } catch (\Throwable $ex) {
            $e->update(['status' => EInvoice::SIGNED, 'sent_at' => null]);
            throw $ex;
        }
        $e->update($r['refused']
            ? ['status' => EInvoice::SIGNED, 'sent_at' => null, 'ttn_message' => $r['message'] ?: 'El Fatoora gave no confirmation.']
            : ['ttn_id' => $r['id'], 'ttn_message' => $r['message']]);

        return $e;
    }

    /** Ask TTN what became of a sent invoice. */
    public static function refreshStatus(EInvoice $e): EInvoice
    {
        if ($e->status !== EInvoice::SENT) {
            throw new InvalidTransition('Only a sent invoice has a status to check.');
        }
        try {
            $r = ElFatooraClient::consult($e->number, $e->ttn_id);
        } catch (NoAnswer $ex) {
            throw new InvalidTransition($ex->getMessage());
        }
        if ($r === null) {
            // No confirmation when sending, and TTN has no trace either: it can be sent again.
            if (! $e->ttn_id && $e->sent_at?->lt(now()->subMinutes(30))) {
                $e->update(['status' => EInvoice::SIGNED, 'sent_at' => null, 'ttn_message' => 'El Fatoora has no trace of this invoice. It can be sent again.']);
            }

            return $e;
        }
        if ($r['reference'] !== '') {
            $qr = null;
            if ($r['xml'] && self::sameDocument($e, $r['xml'])) {
                $qr = self::ttnAnswer($r['xml'])['qr'];
                $e->signed_xml = $r['xml'];
            }

            return self::accept($e, $r['reference'], $qr);
        }
        if ($r['errors']) {
            $e->update(['status' => EInvoice::REJECTED, 'errors' => $r['errors']]);
        }

        return $e;
    }

    /** Import a file signed elsewhere, or the file TTN returned with its reference. */
    public static function import(string $xml): EInvoice
    {
        $number = XadesSigner::xpath(XadesSigner::load($xml))->evaluate('string(/TEIF/InvoiceBody/Bgm/DocumentIdentifier)');
        $e = EInvoice::where('number', $number)->first();
        if (! $e) {
            throw new InvalidTransition("No prepared e-invoice has the number '{$number}'.");
        }
        if ($e->status === EInvoice::ACCEPTED) {
            throw new InvalidTransition('This e-invoice is already accepted.');
        }
        if (! self::sameDocument($e, $xml)) {
            throw new InvalidTransition('The content of this file differs from the invoice prepared in the ERP.');
        }
        $check = XadesSigner::verify($xml);
        if ($check['errors']) {
            throw new InvalidTransition(implode(' ', $check['errors']));
        }
        $ttn = self::ttnAnswer($xml);
        if ($ttn['reference'] !== '') {
            if ($errors = XadesSigner::verify($xml, 'SigTTN')['errors']) {
                throw new InvalidTransition("TTN's reference is not backed by its signature. ".implode(' ', $errors));
            }
            $e->fill(['signed_xml' => $xml, 'signer' => $check['signer'], 'signed_at' => $e->signed_at ?? now(), 'sent_at' => $e->sent_at ?? now()]);

            return self::accept($e, $ttn['reference'], $ttn['qr']);
        }
        if ($e->isLocked()) {
            throw new InvalidTransition('This document was already sent to El Fatoora.');
        }

        return self::markSigned($e, $xml, $check['signer']);
    }

    private static function accept(EInvoice $e, string $reference, ?string $qr): EInvoice
    {
        $e->fill(['status' => EInvoice::ACCEPTED, 'ttn_reference' => $reference, 'ttn_qr' => $qr, 'accepted_at' => now(), 'errors' => null, 'ttn_message' => null])->save();

        return $e;
    }

    private static function sameDocument(EInvoice $e, string $xml): bool
    {
        return hash_equals(XadesSigner::fingerprint($e->xml), XadesSigner::fingerprint($xml));
    }

    /** @return array{reference: string, qr: ?string} */
    private static function ttnAnswer(string $xml): array
    {
        $xp = XadesSigner::xpath(XadesSigner::load($xml));
        $qr = preg_replace('/\s+/', '', $xp->evaluate('string(/TEIF/RefTtnVal/ReferenceCEV)'));
        // Printed on the PDF, so only a real PNG is kept.
        $isPng = str_starts_with((string) base64_decode($qr, true), "\x89PNG\r\n\x1a\n");

        return ['reference' => trim($xp->evaluate('string(/TEIF/RefTtnVal/ReferenceTTN)')), 'qr' => $isPng ? $qr : null];
    }

    // ---------------- certificate

    /** Read the PKCS#12 file named in the server's settings. */
    public static function certificate(): array
    {
        $path = (string) config('services.elfatoora.certificate_path');
        if ($path === '' || ! is_file($path)) {
            throw new InvalidTransition('No signing certificate is installed on the server.');
        }
        $c = [];
        if (! @openssl_pkcs12_read(file_get_contents($path), $c, (string) config('services.elfatoora.certificate_password'))) {
            throw new InvalidTransition('The signing certificate could not be opened: check its password and that it is a .p12 or .pfx file.');
        }
        $info = openssl_x509_parse($c['cert']);
        if ($info['validTo_time_t'] < now()->timestamp || $info['validFrom_time_t'] > now()->timestamp) {
            throw new InvalidTransition('The signing certificate has expired or is not valid yet.');
        }

        return $c + ['name' => XadesSigner::name($info), 'expires' => Carbon::createFromTimestamp($info['validTo_time_t'])->toDateString()];
    }

    /** For the screen: what is set up, without any secret. */
    public static function setup(): array
    {
        $company = CompanyProfile::current();
        try {
            $c = self::certificate();
            $certificate = ['installed' => true, 'name' => $c['name'], 'expires' => $c['expires'], 'error' => null];
        } catch (InvalidTransition $e) {
            $missing = ! is_file((string) config('services.elfatoora.certificate_path'));
            $certificate = ['installed' => false, 'name' => null, 'expires' => null, 'error' => $missing ? null : $e->getMessage()];
        }

        return ['scope' => $company->einvoice_scope ?: 'off', 'since' => $company->einvoice_since?->toDateString(),
            'connected' => ElFatooraClient::configured(), 'certificate' => $certificate];
    }
}
