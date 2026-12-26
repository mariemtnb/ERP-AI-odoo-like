<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\CorporateTaxReturn;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProvisionalInstallment;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\CorporateTaxService;
use App\Services\DocumentService;
use App\Services\OfficialForms\OfficialForm;
use App\Services\OfficialForms\OfficialFormData;
use App\Services\PaymentService;
use App\Services\StockService;
use App\Services\TaxDeclarationService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The ministry's Arabic forms, filled in with the figures of the books. */
class OfficialFormsTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->travelTo('2026-04-10 10:00:00');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        CompanyProfile::current()->update(['legal_name' => 'Test SARL', 'tax_id' => '7654321A', 'vat_code' => 'A', 'category_code' => 'M',
            'establishment_code' => '000', 'postal_code' => '1002', 'city' => 'Tunis', 'stamp_duty_enabled' => true, 'stamp_duty_amount' => 1,
            'tcl_rate' => 0.2, 'fodec_rate' => 0]);
    }

    private function sell(string $date, float $gross): void
    {
        $p = Product::create(['sku' => 'P1', 'name' => 'Item', 'sale_price' => 10, 'cost_price' => 0, 'unit' => 'pcs']);
        StockService::recordMovement(productId: $p->id, movementType: StockMovement::TYPE_IN, quantity: 100, user: $this->manager, reason: 'seed');
        $s = Sale::create(['number' => 'SO-1', 'customer_id' => Customer::create(['name' => 'Client', 'payment_terms_days' => 3650])->id,
            'sale_date' => $date, 'created_by' => $this->manager->id]);
        SaleLine::create(['sale_id' => $s->id, 'product_id' => $p->id, 'quantity' => 1, 'unit_price' => $gross, 'tax_rate' => 19]);
        $s->load('lines')->recomputeTotal();
        DocumentService::confirmSale($s->fresh(), $this->manager);
    }

    private function pay(float $gross, string $code, float $rate, ?string $taxId): Payment
    {
        $supplier = Supplier::create(['name' => 'Fournisseur '.$taxId, 'tax_id' => $taxId ?? '', 'address' => 'Sfax']);

        return PaymentService::record(['direction' => 'outbound', 'method' => 'cash', 'supplier_id' => $supplier->id, 'payment_date' => '2026-03-15',
            'amount' => $gross * (1 - $rate / 100), 'withholding_amount' => $gross * $rate / 100, 'withholding_rate' => $rate,
            'withholding_code' => $code], $this->manager);
    }

    /** Every value goes to a place that exists on the form. */
    private function assertPlaced(string $form, array $values): void
    {
        $fields = json_decode(file_get_contents(resource_path("forms/dgi/{$form}.json")), true);
        foreach ($values as $name => $value) {
            if ((string) $value !== '') {
                $this->assertArrayHasKey($name, $fields, "{$form}: nowhere to write {$name} = {$value}");
            }
        }
    }

    public function test_monthly_declaration_carries_the_figures_of_the_month(): void
    {
        $this->sell('2026-03-05', 1190);
        $this->pay(1000, 'rent', 10, '1234567A/A/M/000');   // a company
        $this->pay(500, 'rent', 10, '12345678');            // a person, by identity card
        $d = TaxDeclarationService::create('2026-03', $this->manager);
        $v = OfficialFormData::monthly($d);

        $this->assertPlaced('declaration-mensuelle-2026', $v);
        $this->assertSame(['03', '2026', '7654321A'], [$v['month'], $v['year'], $v['matricule']]);
        $this->assertSame(['1 000,000', '190,000'], [$v['vat.19.base'], $v['vat.19.due']]);
        $this->assertSame(['1 000,000', '100,000'], [$v['rs.4.res.legal.base'], $v['rs.4.res.legal.amount']]);
        $this->assertSame(['500,000', '50,000'], [$v['rs.4.res.phys.base'], $v['rs.4.res.phys.amount']]);
        $this->assertSame('150,000', $v['rs.total']);
        $this->assertSame(['ب', 'X', 'X'], [$v['vat.sign2'], $v['x.vat'], $v['x.withholding']]);
        $this->assertSame(number_format($d->data['total'], 3, ',', ' '), $v['sum.total.total']);

        $pdf = $this->actingAs($this->manager, 'api')->get("/api/v1/tax-declarations/{$d->id}/official")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_provisional_instalment_and_company_tax_return(): void
    {
        $this->sell('2025-05-10', 11900);
        $return = CorporateTaxService::create(2025, $this->manager);
        $v = OfficialFormData::corporateTax(CorporateTaxReturn::first());
        $this->assertPlaced('impot-societes-2026', $v);
        $this->assertSame(['2025', 'ر', 'م'], [$v['year'], $v['accounting.sign'], $v['result.sign']]);
        $this->assertSame(number_format($return->data['tax_due'], 3, ',', ' '), $v['tax']);

        CorporateTaxService::generateInstallments(2026, 5000);
        $i = ProvisionalInstallment::where('number', 2)->firstOrFail();
        $v = OfficialFormData::installment($i);
        $this->assertPlaced('acompte-provisionnel', $v);
        $this->assertSame(['2', '2026', '5 000,000', '1 500,000'], [$v['number'], $v['year'], $v['tax'], $v['due']]);

        foreach (["corporate-tax/returns/{$return->id}/official", "corporate-tax/installments/{$i->id}/official"] as $url) {
            $this->assertStringStartsWith('%PDF', $this->actingAs($this->manager, 'api')->get("/api/v1/{$url}")->assertOk()->getContent());
        }
    }

    public function test_withholding_certificate_identifies_a_company_or_a_person(): void
    {
        $company = OfficialFormData::withholdingCertificate($this->pay(2000, 'purchases', 1.5, '1234567A/A/M/000')->load('supplier'));
        $this->assertPlaced('certificat-retenue', array_diff_key($company, ['b.cin' => 1]));
        $this->assertSame(['2 000,000', '1,5%', '30,000'], [$company['row.0.base'], $company['row.0.rate'], $company['row.0.amount']]);
        $this->assertSame(['1234567A', 'A', 'M', '000'], [$company['b.matricule'], $company['b.vat_code'], $company['b.category'], $company['b.branch']]);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $company['row.0.kind']);

        $person = OfficialFormData::withholdingCertificate($this->pay(300, 'rent', 10, '12345678')->load('supplier'));
        $this->assertSame(['', '12345678'], [$person['b.matricule'], $person['b.cin']]);
    }

    public function test_employer_declaration_adds_sheets_for_the_annexes(): void
    {
        for ($n = 1; $n <= 22; $n++) {
            $this->pay(100, 'rent', 10, sprintf('%07dA/A/M/000', $n));
        }
        $sheets = OfficialFormData::employer(2026);
        // Three pages of summary, annex II cover, then two sheets of 21 and 1 suppliers.
        $this->assertSame([1, 2, 3, 7, 8, 9, 8, 9], array_column($sheets, 0));
        $this->assertSame('    22', $sheets[3][1]['h2.count']);
        $this->assertSame('22', $sheets[6][1]['a2.0.n']);
        $this->assertArrayNotHasKey('b2.21.gross', $sheets[5][1]);
        $this->assertSame('2 200,000', $sheets[7][1]['b2.21.gross']);
        $this->assertStringStartsWith('%PDF', $this->actingAs($this->manager, 'api')->get('/api/v1/employer-declaration/2026/official')->assertOk()->getContent());
    }

    public function test_blank_forms_can_be_downloaded(): void
    {
        $this->actingAs($this->manager, 'api');
        $this->getJson('/api/v1/official-forms')->assertOk()->assertJsonCount(count(OfficialForm::FORMS), 'results');
        foreach (array_keys(OfficialForm::FORMS) as $form) {
            $this->assertFileExists(OfficialForm::path($form));
        }
        $this->get('/api/v1/official-forms/acompte-provisionnel')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get('/api/v1/official-forms/unknown')->assertNotFound();
    }
}
