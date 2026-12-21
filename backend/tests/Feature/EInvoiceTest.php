<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CompanyProfile;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\EInvoice;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\CreditNoteService;
use App\Services\DocumentService;
use App\Services\EInvoice\TeifValidator;
use App\Services\EInvoice\XadesSigner;
use App\Services\NotificationScanner;
use App\Services\StockService;
use App\Support\AccountMap;
use App\Support\FrenchAmount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * El Fatoora: TEIF XML, signature, sending, TTN's answers. TTN itself is
 * simulated — its service only answers subscribers.
 */
class EInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAIAQAAAADsdIMmAAAADklEQVR4nGMIZVjFgIQBHpwD/W19h+YAAAAASUVORK5CYII=';

    private User $manager;
    private Customer $customer;
    private Product $product;
    private ?string $p12 = null;
    /** @var array{cert: string, key: \OpenSSLAsymmetricKey} */
    private static ?array $identity = null;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        Http::preventStrayRequests();
        config(['services.elfatoora.certificate_path' => '/nowhere.p12', 'services.elfatoora.url' => null]);
        $this->travelTo('2026-12-10 10:00:00');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->product = Product::create(['sku' => 'AUDIT', 'name' => 'Audit & conseil', 'sale_price' => 0, 'cost_price' => 0, 'unit' => 'heure']);
        StockService::recordMovement(productId: $this->product->id, movementType: StockMovement::TYPE_IN, quantity: 1000, user: $this->manager, reason: 'seed');
        CompanyProfile::current()->update(['legal_name' => 'Société Test SARL', 'address' => '1 rue de Carthage', 'city' => 'Tunis', 'postal_code' => '1000',
            'tax_id' => '7654321B', 'vat_code' => 'A', 'category_code' => 'M', 'establishment_code' => '000', 'trade_register' => 'B123',
            'stamp_duty_enabled' => true, 'stamp_duty_amount' => 1, 'stamp_duty_brackets' => null, 'default_payment_terms_days' => 30,
            'einvoice_scope' => 'business']);
        $this->customer = Customer::create(['name' => 'Client SA', 'tax_id' => '1234567/A/A/M/000', 'address' => 'Sfax', 'payment_terms_days' => 3650]);
    }

    protected function tearDown(): void
    {
        if ($this->p12) {
            @unlink($this->p12);
        }
        parent::tearDown();
    }

    // ---------------- helpers

    private function api(): static
    {
        return $this->actingAs($this->manager, 'api');
    }

    /** 2 h at 119 TTC less 10 % (19 %), plus 1 h at 107 TTC (7 %), plus the 1 TND timbre. */
    private function invoice(?Customer $customer = null): Invoice
    {
        $sale = Sale::create(['number' => 'SO-'.uniqid(), 'customer_id' => ($customer ?? $this->customer)->id, 'sale_date' => '2026-12-10', 'created_by' => $this->manager->id]);
        SaleLine::create(['sale_id' => $sale->id, 'product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 119, 'discount_pct' => 10, 'tax_rate' => 19]);
        SaleLine::create(['sale_id' => $sale->id, 'product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 107, 'tax_rate' => 7]);
        $sale->load('lines')->recomputeTotal();

        return DocumentService::generateInvoice(DocumentService::confirmSale($sale->fresh(), $this->manager)->fresh());
    }

    private function prepare(Invoice|CreditNote $doc): EInvoice
    {
        $id = $this->api()->postJson('/api/v1/einvoices', ['document_type' => $doc instanceof Invoice ? 'invoice' : 'credit_note', 'document_id' => $doc->id])
            ->assertOk()->json('id');

        return EInvoice::findOrFail($id);
    }

    private static function identity(): array
    {
        if (! self::$identity) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $dn = ['countryName' => 'TN', 'organizationName' => 'Test', 'commonName' => 'CACHET TEST'];
            openssl_x509_export(openssl_csr_sign(openssl_csr_new($dn, $key), null, $key, 3650, serial: 123456), $cert);
            self::$identity = compact('cert', 'key');
        }

        return self::$identity;
    }

    private function installCertificate(): void
    {
        ['cert' => $cert, 'key' => $key] = self::identity();
        $this->p12 = tempnam(sys_get_temp_dir(), 'p12');
        openssl_pkcs12_export_to_file($cert, $this->p12, $key, 'secret');
        config(['services.elfatoora.certificate_path' => $this->p12, 'services.elfatoora.certificate_password' => 'secret']);
        $this->travelBack();                                        // the certificate starts today
    }

    private function connect(): void
    {
        config(['services.elfatoora.url' => 'https://ttn.test/EfactService', 'services.elfatoora.login' => 'demo', 'services.elfatoora.password' => 'pw']);
    }

    private static function soap(string $operation, string $inner): string
    {
        return '<S:Envelope xmlns:S="http://schemas.xmlsoap.org/soap/envelope/"><S:Body><ns2:'.$operation.'Response xmlns:ns2="http://services.elfatoura.tradenet.com.tn/">'
            .$inner.'</ns2:'.$operation.'Response></S:Body></S:Envelope>';
    }

    /** What TTN returns: the signed invoice plus its reference, QR code and own signature. */
    private function ttnReturns(string $signed, bool $withSignature = true): string
    {
        $ref = '<RefTtnVal><ReferenceTTN refID="I-88">073620200053562920196810312</ReferenceTTN><ReferenceCEV>'.self::PNG.'</ReferenceCEV>'
            .'<ReferenceDate><DateText format="ddMMyyHHmm" functionCode="I-37">1012261239</DateText></ReferenceDate></RefTtnVal>';
        $xml = str_replace('</TEIF>', $ref.'</TEIF>', $signed);
        if (! $withSignature) {
            return $xml;
        }
        preg_match('#<ds:Signature .*</ds:Signature>#s', $signed, $m);
        $sig = str_replace(['SigFrs', 'r-id-frs'], ['SigTTN', 'r-id-ttn'], $m[0]);
        $doc = XadesSigner::load(str_replace('</TEIF>', $sig.'</TEIF>', $xml));
        $xp = XadesSigner::xpath($doc);
        $digest = fn (string $s) => base64_encode(hash('sha256', $s, true));
        $content = XadesSigner::load($xml);
        $s = $content->getElementsByTagNameNS(XadesSigner::DS, 'Signature')->item(0);
        $s->parentNode->removeChild($s);
        $mine = '//ds:Signature[@Id="SigTTN"]';
        $xp->query("{$mine}/ds:SignedInfo/ds:Reference[1]/ds:DigestValue")->item(0)->textContent = $digest($content->C14N(true));
        $xp->query("{$mine}/ds:SignedInfo/ds:Reference[2]/ds:DigestValue")->item(0)->textContent = $digest($xp->query("{$mine}//xades:SignedProperties")->item(0)->C14N(true));
        openssl_sign($xp->query("{$mine}/ds:SignedInfo")->item(0)->C14N(true), $value, self::identity()['key'], OPENSSL_ALGO_SHA256);
        $xp->query("{$mine}/ds:SignatureValue")->item(0)->textContent = base64_encode($value);

        return $doc->saveXML();
    }

    private function import(string $xml)
    {
        return $this->api()->post('/api/v1/einvoices/import', ['file' => UploadedFile::fake()->createWithContent('f.xml', $xml)], ['Accept' => 'application/json']);
    }

    // ---------------- tests

    public function test_teif_follows_ttn_schema_with_amounts_excluding_vat(): void
    {
        $invoice = $this->invoice();
        $invoice->update(['issued_at' => '2026-12-10 10:00:00']);
        $e = $this->prepare($invoice);
        $this->assertSame([], TeifValidator::errors($e->xml));

        $xp = XadesSigner::xpath(XadesSigner::load($e->xml));
        $v = fn (string $q) => $xp->evaluate("string({$q})");
        $this->assertSame('7654321BAM000', $v('//MessageSenderIdentifier'));
        $this->assertSame('1234567AAM000', $v('//MessageRecieverIdentifier'));
        $this->assertSame('I-11', $v('//DocumentType/@code'));
        $this->assertSame('101226', $v('//Dtm/DateText[@functionCode="I-31"]'));
        $this->assertSame('Audit & conseil', $v('//Lin[1]/LinImd/ItemDescription'));
        $this->assertSame('100.000', $v('//Lin[1]//Moa[@amountTypeCode="I-183"]/Amount'));
        $this->assertSame('180.000', $v('//Lin[1]//Moa[@amountTypeCode="I-171"]/Amount'));
        $this->assertSame('10', $v('//Lin[1]/LinAlc/Pcd/Percentage'));
        $this->assertSame('280.000', $v('//InvoiceMoa//Moa[@amountTypeCode="I-176"]/Amount'));
        $this->assertSame('41.200', $v('//InvoiceMoa//Moa[@amountTypeCode="I-181"]/Amount'));      // 34.200 + 7.000
        $this->assertSame('322.200', $v('//InvoiceMoa//Moa[@amountTypeCode="I-180"]/Amount'));     // + 1.000 timbre
        $this->assertSame('TROIS CENT VINGT-DEUX DINARS ET DEUX CENTS MILLIMES', $v('//InvoiceMoa//AmountDescription'));
        $this->assertSame('1.000', $v('//InvoiceTaxDetails[Tax/TaxTypeName/@code="I-1601"]//Amount'));
    }

    public function test_validator_applies_the_rules_libxml_cannot_read(): void
    {
        $xml = $this->prepare($this->invoice())->xml;
        $this->assertNotEmpty(TeifValidator::errors(str_replace('1234567AAM000', '1234567IAM000', $xml)));      // I is never a control key
        $this->assertNotEmpty(TeifValidator::errors(str_replace('>322.200<', '>322.300<', $xml)));
        $this->assertNotEmpty(TeifValidator::errors(preg_replace('#<InvoiceTax>.*</InvoiceTax>#s', '', $xml)));
        $this->assertNotEmpty(TeifValidator::errors(preg_replace('#<DocumentIdentifier>[^<]+#', '<DocumentIdentifier>INV/1', $xml)));
    }

    public function test_avoir_refers_to_the_original_invoice(): void
    {
        $invoice = $this->invoice();
        $note = CreditNoteService::createFromSale($invoice->sale, [['product' => $this->product->id, 'quantity' => 1, 'unit_price' => 107]], true, 'Retour', $this->manager);
        $e = $this->prepare($note);
        $xp = XadesSigner::xpath(XadesSigner::load($e->xml));
        $this->assertSame('I-12', $xp->evaluate('string(//DocumentType/@code)'));
        $this->assertSame($invoice->number, $xp->evaluate('string(//DocumentReferences//Reference[@refID="I-89"])'));
        $this->assertSame([], TeifValidator::errors($e->xml));
    }

    public function test_missing_information_is_listed_and_blocks(): void
    {
        $this->customer->update(['tax_id' => '', 'einvoice_mode' => 'always']);
        $invoice = $this->invoice();
        $this->api()->getJson('/api/v1/einvoices')->assertOk()->assertJsonPath('pending.0.issues', ['customer_tax_id']);
        $this->api()->postJson('/api/v1/einvoices', ['document_type' => 'invoice', 'document_id' => $invoice->id])->assertStatus(422);
        // A private person is identified by CIN, a foreign customer by their own tax number.
        $this->customer->update(['tax_id' => '01234567']);
        $this->assertStringContainsString('<MessageRecieverIdentifier type="I-02">01234567<', $this->prepare($invoice->fresh())->xml);
        $this->customer->update(['tax_id' => 'FR 40 303265045', 'country' => 'FR']);
        $this->assertStringContainsString('<MessageRecieverIdentifier type="I-04">FR40303265045<', $this->prepare($invoice->fresh())->xml);
    }

    public function test_scope_settings_decide_which_invoices_are_required(): void
    {
        $person = Customer::create(['name' => 'Particulier', 'tax_id' => '01234567', 'payment_terms_days' => 3650]);
        $business = $this->invoice();
        $private = $this->invoice($person);
        $pending = fn () => array_column($this->api()->getJson('/api/v1/einvoices')->json('pending'), 'number');

        $this->assertSame([$business->number], $pending());
        CompanyProfile::current()->update(['einvoice_scope' => 'all']);
        $this->assertSame([$business->number, $private->number], $pending());
        $this->customer->update(['einvoice_mode' => 'never']);
        $this->assertSame([$private->number], $pending());
        CompanyProfile::current()->update(['einvoice_scope' => 'selected']);
        $this->assertSame([], $pending());
        $person->update(['einvoice_mode' => 'always']);
        $this->assertSame([$private->number], $pending());
        CompanyProfile::current()->update(['einvoice_since' => '2027-01-01']);
        $this->assertSame([], $pending());

        // Only some activities: the invoice must sell a product of those categories.
        $this->customer->update(['einvoice_mode' => 'auto']);
        $services = Category::create(['name' => 'Services']);
        CompanyProfile::current()->update(['einvoice_scope' => 'business', 'einvoice_since' => null, 'einvoice_category_ids' => [$services->id]]);
        $this->assertSame([$private->number], $pending());
        $this->product->update(['category_id' => $services->id]);
        $this->assertSame([$business->number, $private->number], $pending());
        CompanyProfile::current()->update(['einvoice_scope' => 'off']);
        $this->assertSame([], $pending());
    }

    public function test_signature_is_verifiable_and_detects_changes(): void
    {
        $this->installCertificate();
        $e = $this->prepare($this->invoice());
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/sign")->assertOk()->assertJsonPath('status', 'signed')->assertJsonPath('signer', 'CACHET TEST');
        $signed = $e->fresh()->signed_xml;

        $this->assertSame([], XadesSigner::verify($signed)['errors']);
        $this->assertSame([], TeifValidator::errors($signed));
        $this->assertNotEmpty(XadesSigner::verify(str_replace('>322.200<', '>999.200<', $signed))['errors']);
        $this->assertNotEmpty(XadesSigner::verify(str_replace('>Fournisseur<', '>Autre<', $signed))['errors']);
        $this->api()->get("/api/v1/einvoices/{$e->id}/xml")->assertOk()->assertHeader('Content-Disposition', "attachment; filename=\"{$e->number}.xml\"");
    }

    public function test_signing_without_certificate_or_with_wrong_password_is_refused(): void
    {
        $e = $this->prepare($this->invoice());
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/sign")->assertStatus(422);
        $this->installCertificate();
        config(['services.elfatoora.certificate_password' => 'wrong']);
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/sign")->assertStatus(422);
        $this->assertSame('draft', $e->fresh()->status);
    }

    public function test_file_signed_elsewhere_can_be_imported_only_if_unchanged(): void
    {
        $e = $this->prepare($this->invoice());
        ['cert' => $cert, 'key' => $key] = self::identity();
        $this->import(XadesSigner::sign(str_replace('Client SA', 'Client SB', $e->xml), $cert, $key))->assertStatus(422);
        $this->import($e->xml)->assertStatus(422);                  // not signed
        $this->import(XadesSigner::sign($e->xml, $cert, $key))->assertOk()->assertJsonPath('status', 'signed');
    }

    public function test_send_then_accepted_with_reference_and_qr_on_the_pdf(): void
    {
        $this->installCertificate();
        $this->connect();
        $invoice = $this->invoice();
        $e = $this->prepare($invoice);
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/send")->assertStatus(422);       // unsigned
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/sign")->assertOk();
        $signed = $e->fresh()->signed_xml;

        Http::fake(fn ($request) => Http::response(str_contains($request->body(), 'saveEfact')
            ? self::soap('saveEfact', '<return>Facture enregistree sous le numero 445566</return>')
            : self::soap('consultEfact', "<return><documentNumber>{$e->number}</documentNumber><generatedRef>073620200053562920196810312</generatedRef><xmlContent>"
                .base64_encode($this->ttnReturns($signed)).'</xmlContent></return>')));

        $this->api()->postJson("/api/v1/einvoices/{$e->id}/send")->assertOk()->assertJsonPath('status', 'sent')->assertJsonPath('ttn_id', '445566');
        Http::assertSent(fn ($r) => str_contains($r->body(), '<matricule>7654321BAM000</matricule>') && str_contains($r->body(), base64_encode($signed)));
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/send")->assertStatus(422);       // never twice
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/rebuild")->assertStatus(422);    // TTN holds it

        $this->artisan('einvoices:refresh')->assertSuccessful();
        $e->refresh();
        $this->assertSame('accepted', $e->status);
        $this->assertSame('073620200053562920196810312', $e->ttn_reference);
        $this->assertSame(self::PNG, $e->ttn_qr);

        $html = view('reports.invoice', ['invoice' => $invoice->fresh(), 'sale' => $invoice->sale->load('lines.product', 'customer')])->render();
        $this->assertStringContainsString('073620200053562920196810312', $html);
        $this->assertStringContainsString(self::PNG, $html);
        $this->api()->get("/api/v1/sales/{$invoice->sale_id}/invoice")->assertOk();
    }

    public function test_rejection_alerts_and_allows_a_corrected_resend(): void
    {
        $this->installCertificate();
        $this->connect();
        $e = $this->prepare($this->invoice());
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/sign")->assertOk();
        Http::fake(fn ($request) => Http::response(str_contains($request->body(), 'saveEfact')
            ? self::soap('saveEfact', '<return>Facture enregistree sous le numero 77</return>')
            : self::soap('consultEfact', "<return><documentNumber>{$e->number}</documentNumber><listAcknowlegments><message>Certificat revoque</message></listAcknowlegments></return>")));
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/send")->assertOk();
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/refresh")->assertOk()->assertJsonPath('status', 'rejected')->assertJsonPath('errors.0', 'Certificat revoque');
        $this->assertSame(1, NotificationScanner::scan()['einvoices_rejected']);
        $this->assertSame(0, NotificationScanner::scan()['einvoices_rejected']);
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/rebuild")->assertOk()->assertJsonPath('status', 'draft')->assertJsonPath('errors', []);
    }

    public function test_refusals_and_silence_from_ttn(): void
    {
        $this->installCertificate();
        $e = $this->prepare($this->invoice());
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/sign")->assertOk();
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/send")->assertStatus(422);       // no connection set up
        $this->assertSame('signed', $e->fresh()->status);

        $this->connect();
        $answer = fn () => Http::response(self::soap('saveEfact', '<return>Erreur : mot de passe incorrect 401</return>'));
        Http::fake(function () use (&$answer) {
            return $answer();
        });
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/send")->assertOk()->assertJsonPath('status', 'signed')->assertJsonPath('ttn_id', null);

        $answer = fn () => throw new ConnectionException('cURL error 7: Failed to connect');
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/send")->assertStatus(422);
        $this->assertSame('signed', $e->fresh()->status);

        // No answer: it may have arrived, so it is not offered for resending until TTN says it has no trace.
        $answer = fn () => throw new ConnectionException('cURL error 28: Operation timed out after 60000 milliseconds with 0 bytes received');
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/send")->assertOk()->assertJsonPath('status', 'sent');
        $answer = fn () => Http::response(self::soap('consultEfact', ''));
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/refresh")->assertOk()->assertJsonPath('status', 'sent');
        $this->travel(31)->minutes();
        $this->api()->postJson("/api/v1/einvoices/{$e->id}/refresh")->assertOk()->assertJsonPath('status', 'signed');
    }

    public function test_ttn_answer_file_is_accepted_only_with_ttn_signature(): void
    {
        $e = $this->prepare($this->invoice());
        ['cert' => $cert, 'key' => $key] = self::identity();
        $signed = XadesSigner::sign($e->xml, $cert, $key);
        $this->import($this->ttnReturns($signed, false))->assertStatus(422);
        $this->import($this->ttnReturns($signed))->assertOk()->assertJsonPath('status', 'accepted')->assertJsonPath('ttn_reference', '073620200053562920196810312');
        $this->import($signed)->assertStatus(422);                  // final
    }

    public function test_employees_have_no_access(): void
    {
        $employee = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->actingAs($employee, 'api')->getJson('/api/v1/einvoices')->assertForbidden();
    }

    public function test_amounts_in_words(): void
    {
        foreach (['80' => 'quatre-vingts dinars', '81' => 'quatre-vingt-un dinars', '71.001' => 'soixante et onze dinars et un millime', '200' => 'deux cents dinars',
            '1280.5' => 'mille deux cent quatre-vingts dinars et cinq cents millimes', '80000' => 'quatre-vingt mille dinars', '1000000' => 'un million de dinars'] as $n => $text) {
            $this->assertSame($text, FrenchAmount::dinars((float) $n));
        }
    }
}
