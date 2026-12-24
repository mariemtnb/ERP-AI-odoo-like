<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\FiscalObligation;
use App\Models\Payment;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\TejDeclaration;
use App\Models\User;
use App\Models\VendorBill;
use App\Services\FiscalCalendarService;
use App\Services\StockService;
use App\Services\TejService;
use App\Services\VendorBillService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** TEJ: retenue certificates as a monthly XML file, checked against the DGI schema. */
class TejTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private Supplier $supplier;
    private Product $p19;
    private Product $p7;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->travelTo('2026-04-10 10:00:00');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->p19 = Product::create(['sku' => 'P19', 'name' => 'Item 19', 'sale_price' => 10, 'cost_price' => 0, 'unit' => 'pcs']);
        $this->p7 = Product::create(['sku' => 'P7', 'name' => 'Item 7', 'sale_price' => 10, 'cost_price' => 0, 'unit' => 'pcs']);
        foreach ([$this->p19, $this->p7] as $p) {
            StockService::recordMovement(productId: $p->id, movementType: StockMovement::TYPE_IN, quantity: 1000, user: $this->manager, reason: 'seed');
        }
        $this->supplier = Supplier::create(['name' => 'Fournitures du Sud SARL', 'tax_id' => '1234567/A/M/000',
            'address' => 'Route de Gabès, Sfax', 'email' => 'contact@fds.tn', 'phone' => '74 000 000']);
        CompanyProfile::current()->update(['legal_name' => 'Société Test SARL', 'tax_id' => '7654321',
            'vat_code' => 'B', 'category_code' => 'M', 'establishment_code' => '000', 'city' => 'Tunis']);
    }

    /** A received purchase billed with the given [product, amount TTC, rate] lines. */
    private function bill(array $lines): VendorBill
    {
        $po = PurchaseOrder::create(['number' => 'PO-'.uniqid(), 'supplier_id' => $this->supplier->id,
            'status' => PurchaseOrder::STATUS_RECEIVED, 'order_date' => '2026-03-01', 'received_date' => '2026-03-01',
            'created_by' => $this->manager->id]);
        foreach ($lines as [$product, $amount, $rate]) {
            PurchaseOrderLine::create(['purchase_order_id' => $po->id, 'product_id' => $product->id,
                'quantity' => 1, 'received_qty' => 1, 'unit_price' => $amount, 'tax_rate' => $rate]);
        }
        $po->load('lines')->recomputeTotal();

        return VendorBillService::record($this->supplier, $po->load('lines'),
            array_map(fn ($l) => ['product' => $l[0]->id, 'quantity' => 1, 'unit_price' => $l[1], 'tax_rate' => $l[2]], $lines),
            '2026-03-02', $this->manager);
    }

    private function payBill(VendorBill $bill, string $date = '2026-03-15'): Payment
    {
        $res = $this->actingAs($this->manager, 'api')->postJson('/api/v1/payments', [
            'direction' => 'outbound', 'method' => 'cash', 'payment_date' => $date,
            'gross_amount' => (float) $bill->total_amount, 'withholding_code' => 'purchases',
            'reference_type' => 'vendor_bill', 'reference_id' => $bill->id,
        ])->assertCreated();

        return Payment::findOrFail($res->json('id'));
    }

    private function api()
    {
        return $this->actingAs($this->manager, 'api');
    }

    private function xml(TejDeclaration $d): \DOMXPath
    {
        $doc = new \DOMDocument;
        $doc->loadXML($d->fresh()->xml);

        return new \DOMXPath($doc);
    }

    public function test_initial_file_matches_the_official_schema_and_amounts(): void
    {
        $payment = $this->payBill($this->bill([[$this->p19, 1190, 19]]));

        $month = $this->api()->getJson('/api/v1/tej/2026/3')->assertOk();
        $month->assertJsonPath('counts.pending', 1)->assertJsonPath('deadline', '2026-04-30')
            ->assertJsonPath('rows.0.operation_code', 'RS7_000001')->assertJsonPath('rows.0.issues', []);
        $this->assertEqualsWithDelta(50.0, (float) $month->json('fine_at_risk'), 0.001); // 30 % of 17.850 < 50 → minimum

        $res = $this->api()->postJson('/api/v1/tej/declarations', ['year' => 2026, 'month' => 3])->assertCreated()
            ->assertJsonPath('filename', '7654321B-2026-03-0.xml')->assertJsonPath('added_count', 1);
        $d = TejDeclaration::findOrFail($res->json('id'));

        $this->assertSame([], TejService::validate($d->xml));
        $x = $this->xml($d);
        $this->assertSame('7654321B', $x->evaluate('string(/DeclarationsRS/Declarant/Identifiant)'));
        $this->assertSame('PM', $x->evaluate('string(/DeclarationsRS/Declarant/CategorieContribuable)'));
        $this->assertSame('03', $x->evaluate('string(//ReferenceDeclaration/MoisDepot)'));
        $c = '//AjouterCertificats/Certificat';
        $this->assertSame('1234567A', $x->evaluate("string($c/Beneficiaire/IdTaxpayer/MatriculeFiscal/Identifiant)"));
        $this->assertSame('15/03/2026', $x->evaluate("string($c/DatePayement)"));
        $this->assertSame($payment->certificate_number, $x->evaluate("string($c/Ref_certif_chez_declarant)"));
        $op = "$c/ListeOperations/Operation";
        $this->assertSame('RS7_000001', $x->evaluate("string($op/@IdTypeOperation)"));
        $this->assertSame('1000000', $x->evaluate("string($op/MontantHT)"));   // millimes
        $this->assertSame('19.00', $x->evaluate("string($op/TauxTVA)"));
        $this->assertSame('190000', $x->evaluate("string($op/MontantTVA)"));
        $this->assertSame('1190000', $x->evaluate("string($op/MontantTTC)"));
        $this->assertSame('1.50', $x->evaluate("string($op/TauxRS)"));
        $this->assertSame('17850', $x->evaluate("string($op/MontantRS)"));
        $this->assertSame('1172150', $x->evaluate("string($op/MontantNetServi)"));
        $this->assertSame('17850', $x->evaluate("string($c/TotalPayement/TotalMontantRS)"));

        $this->assertSame('in_draft', TejService::state($payment->fresh()));
        $this->api()->get("/api/v1/tej/declarations/{$d->id}/xml")->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="7654321B-2026-03-0.xml"');
    }

    public function test_mixed_tva_rates_give_one_operation_each_and_add_up_exactly(): void
    {
        $this->payBill($this->bill([[$this->p19, 833.333, 19], [$this->p7, 401.111, 7]]));
        $d = TejDeclaration::findOrFail($this->api()->postJson('/api/v1/tej/declarations', ['year' => 2026, 'month' => 3])
            ->assertCreated()->json('id'));
        $x = $this->xml($d);

        $this->assertSame(2.0, $x->evaluate('count(//Operation)'));
        $sum = fn ($f) => (int) $x->evaluate("sum(//Operation/$f)");
        $this->assertSame(1234444, $sum('MontantTTC'));
        $this->assertSame((int) $x->evaluate('string(//TotalMontantTTC)'), $sum('MontantTTC'));
        $this->assertSame((int) $x->evaluate('string(//TotalMontantRS)'), $sum('MontantRS'));
        $this->assertSame(18517, $sum('MontantRS'));                      // 1.5 % of 1 234.444
        foreach ($x->query('//Operation') as $op) {
            $v = fn ($n) => (int) $op->getElementsByTagName($n)->item(0)->textContent;
            $this->assertSame($v('MontantTTC'), $v('MontantHT') + $v('MontantTVA'));
            $this->assertSame($v('MontantNetServi'), $v('MontantTTC') - $v('MontantRS'));
        }
    }

    public function test_individual_with_cin_and_missing_data_is_blocked(): void
    {
        $this->supplier->update(['tej_id_type' => 'cin', 'tej_id_number' => '0123456', 'email' => '', 'tax_id' => '']);
        $this->payBill($this->bill([[$this->p19, 1190, 19]]));

        $issues = $this->api()->getJson('/api/v1/tej/2026/3')->json('rows.0.issues');
        $this->assertSame(['cin', 'birth_date', 'email'], $issues);
        $this->api()->postJson('/api/v1/tej/declarations', ['year' => 2026, 'month' => 3])->assertStatus(422);

        $this->api()->patchJson("/api/v1/suppliers/{$this->supplier->id}", [
            'tej_id_number' => '01234567', 'birth_date' => '1980-05-04', 'email' => 'salah@mail.tn',
        ])->assertOk();
        $d = TejDeclaration::findOrFail($this->api()->postJson('/api/v1/tej/declarations', ['year' => 2026, 'month' => 3])
            ->assertCreated()->json('id'));
        $x = $this->xml($d);
        $this->assertSame('2', $x->evaluate('string(//IdTaxpayer/CIN/TypeIdentifiant)'));
        $this->assertSame('04/05/1980', $x->evaluate('string(//IdTaxpayer/CIN/DateNaissance)'));
        $this->assertSame('PP', $x->evaluate('string(//IdTaxpayer/CIN/CategorieContribuable)'));
    }

    public function test_schema_check_rejects_a_broken_file(): void
    {
        $this->payBill($this->bill([[$this->p19, 1190, 19]]));
        $p = TejService::payments(2026, 3);
        $xml = TejService::build(2026, 3, 0, $p, collect(), collect());
        $this->assertSame([], TejService::validate($xml));
        $this->assertNotEmpty(TejService::validate(str_replace('<Identifiant>1234567A</Identifiant>', '<Identifiant>12A</Identifiant>', $xml)));
    }

    public function test_filing_then_rectificative_with_modification_and_cancellation(): void
    {
        $a = $this->payBill($this->bill([[$this->p19, 1190, 19]]));
        $b = $this->payBill($this->bill([[$this->p19, 2380, 19]]), '2026-03-20');
        $first = $this->api()->postJson('/api/v1/tej/declarations', ['year' => 2026, 'month' => 3])->assertCreated()->json('id');
        $this->api()->postJson("/api/v1/tej/declarations/{$first}/file", ['filed_at' => '2026-04-05', 'reference' => 'TEJ-778'])
            ->assertOk()->assertJsonPath('status', 'filed');
        $this->assertSame('filed', TejService::state($a->fresh()));

        // A filed month refuses another initial file and a filed file cannot be deleted.
        $this->api()->postJson('/api/v1/tej/declarations', ['year' => 2026, 'month' => 3])->assertStatus(422);
        $this->api()->deleteJson("/api/v1/tej/declarations/{$first}")->assertStatus(422);

        // A payment entered late, a correction and a cancellation go in the rectificative.
        $c = $this->payBill($this->bill([[$this->p7, 1070, 7]]), '2026-03-28');
        $rect = $this->api()->postJson('/api/v1/tej/declarations', [
            'year' => 2026, 'month' => 3, 'act' => 1, 'modify' => [$a->id], 'cancel' => [$b->id],
        ])->assertCreated()->assertJsonPath('filename', '7654321B-2026-03-1.xml')
            ->assertJsonPath('added_count', 1)->assertJsonPath('modified_count', 1)->assertJsonPath('cancelled_count', 1);
        $d = TejDeclaration::findOrFail($rect->json('id'));
        $this->assertSame([], TejService::validate($d->xml));
        $x = $this->xml($d);
        $this->assertSame('1', $x->evaluate('string(//ActeDepot)'));
        $this->assertSame($c->certificate_number, $x->evaluate('string(//AjouterCertificats/Certificat/Ref_certif_chez_declarant)'));
        $this->assertSame($a->certificate_number, $x->evaluate('string(//ModifierCertificats/Certificat/Ref_certif_chez_declarant)'));
        $this->assertSame($b->certificate_number, $x->evaluate('string(//AnnulerCertificats/Certificat/Ref_certif_chez_declarant)'));

        // Deleting the draft puts things back: the new one pending, the modified one on the filed file.
        $this->api()->deleteJson("/api/v1/tej/declarations/{$d->id}")->assertNoContent();
        $this->assertSame('pending', TejService::state($c->fresh()));
        $this->assertSame('filed', TejService::state($a->fresh()));
        $this->assertSame($first, $a->fresh()->tej_declaration_id);

        // Filed again: the cancellation takes effect.
        $rect = $this->api()->postJson('/api/v1/tej/declarations', ['year' => 2026, 'month' => 3, 'act' => 1, 'cancel' => [$b->id]])
            ->assertCreated()->json('id');
        $this->api()->postJson("/api/v1/tej/declarations/{$rect}/file", ['filed_at' => '2026-04-08'])->assertOk();
        $this->assertSame('cancelled', TejService::state($b->fresh()));
        $this->assertSame('filed', TejService::state($c->fresh()));
    }

    public function test_initial_refuses_modifications_and_cancellations(): void
    {
        $a = $this->payBill($this->bill([[$this->p19, 1190, 19]]));
        $this->api()->postJson('/api/v1/tej/declarations', ['year' => 2026, 'month' => 3, 'cancel' => [$a->id]])->assertStatus(422);
        $this->api()->postJson('/api/v1/tej/declarations', ['year' => 2026, 'month' => 3, 'act' => 1])->assertStatus(422);
        $this->api()->postJson('/api/v1/tej/declarations', ['year' => 2026, 'month' => 2])->assertStatus(422); // nothing to file
    }

    public function test_fiscal_calendar_tracks_the_deadline_and_the_fine(): void
    {
        $this->payBill($this->bill([[$this->p19, 1190, 19]]));
        FiscalObligation::where('code', 'tej_certificates')->update(['created_at' => '2026-01-01']);
        $this->travelTo('2026-05-04 09:00:00');

        $row = collect(FiscalCalendarService::occurrences(now()->subMonths(2), now()))
            ->first(fn ($r) => $r['obligation'] === 'tej_certificates' && $r['subject'] === '2026-03');
        $this->assertSame('overdue', $row['status']);
        $this->assertSame('2026-04-30', $row['due_date']);
        $this->assertEqualsWithDelta(50.0, $row['penalty']['total'], 0.001);

        // Done only by filing on the TEJ page, not by ticking the calendar.
        $this->api()->postJson('/api/v1/fiscal-calendar/tej_certificates/2026-04/done', ['done_at' => '2026-05-04'])->assertStatus(422);

        $id = $this->api()->postJson('/api/v1/tej/declarations', ['year' => 2026, 'month' => 3])->json('id');
        $this->api()->postJson("/api/v1/tej/declarations/{$id}/file", ['filed_at' => '2026-05-04'])->assertOk();
        $row = collect(FiscalCalendarService::occurrences(now()->subMonths(2), now()))
            ->first(fn ($r) => $r['obligation'] === 'tej_certificates' && $r['subject'] === '2026-03');
        $this->assertSame('done', $row['status']);
    }

    public function test_tej_number_is_printed_and_only_managers_see_tej(): void
    {
        $a = $this->payBill($this->bill([[$this->p19, 1190, 19]]));
        $this->api()->patchJson("/api/v1/payments/{$a->id}/tej-number", ['tej_number' => 'TEJ-2026-000123'])
            ->assertOk()->assertJsonPath('tej_number', 'TEJ-2026-000123');
        $this->api()->get("/api/v1/payments/{$a->id}/certificate")->assertOk();

        $employee = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->actingAs($employee, 'api')->getJson('/api/v1/tej')->assertForbidden();
        $this->api()->getJson('/api/v1/tej?year=2026')->assertOk()->assertJsonPath('months.2.pending', 1);
    }
}
