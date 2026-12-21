<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\AssetService;
use App\Services\DocumentService;
use App\Services\PaymentService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Bilan, cash flow, grand livre, journals, lettrage, year-end closing. */
class FinancialStatementsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->travelTo('2026-06-30 10:00:00');
        $this->admin = User::create(['email' => 'a@t.t', 'password' => 'x', 'role' => 'admin']);
        $this->customer = Customer::create(['name' => 'Client SA', 'payment_terms_days' => 365]);
        $company = DB::table('companies')->value('id');
        FiscalYear::query()->delete();
        FiscalYear::create(['company_id' => $company, 'name' => '2025', 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'status' => 'open']);
        FiscalYear::create(['company_id' => $company, 'name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => 'open']);
    }

    private function api(): static
    {
        return $this->actingAs($this->admin, 'api');
    }

    private function entry(string $date, array $lines): void
    {
        AccountingService::post(lines: array_map(fn ($l) => ['account' => $l[0], $l[1] => $l[2], 'label' => 'test'], $lines),
            user: $this->admin, memo: 'test', date: $date);
    }

    /** Half a year: capital, loan, a purchase, a sale, payments, an asset and its depreciation. */
    private function firstHalf2026(): void
    {
        $this->entry('2026-01-02', [[AccountMap::code('bank'), 'debit', 10000], ['101', 'credit', 10000]]);
        $this->entry('2026-01-03', [[AccountMap::code('bank'), 'debit', 5000], [AccountMap::code('loans_payable'), 'credit', 5000]]);

        $p = Product::create(['sku' => 'P', 'name' => 'P', 'sale_price' => 0, 'cost_price' => 0, 'unit' => 'u']);
        $sup = Supplier::create(['name' => 'Fournisseur']);
        $po = PurchaseOrder::create(['number' => 'PO-1', 'supplier_id' => $sup->id, 'status' => PurchaseOrder::STATUS_CONFIRMED,
            'order_date' => '2026-02-01', 'created_by' => $this->admin->id]);
        PurchaseOrderLine::create(['purchase_order_id' => $po->id, 'product_id' => $p->id, 'quantity' => 10, 'unit_price' => 119, 'tax_rate' => 19]);
        DocumentService::receivePurchase($po->fresh(), $this->admin);   // stock 1 000 HT, TVA 190, supplier 1 190

        $s = Sale::create(['number' => 'SO-1', 'customer_id' => $this->customer->id, 'sale_date' => '2026-03-01', 'created_by' => $this->admin->id]);
        SaleLine::create(['sale_id' => $s->id, 'product_id' => $p->id, 'quantity' => 5, 'unit_price' => 476, 'tax_rate' => 19]);
        $s->load('lines')->recomputeTotal();
        DocumentService::confirmSale($s->fresh(), $this->admin);       // revenue 2 000 HT, TVA 380, COGS 500

        PaymentService::record(['direction' => 'inbound', 'method' => 'cash', 'customer_id' => $this->customer->id, 'amount' => 2000,
            'payment_date' => '2026-03-10'], $this->admin);
        PaymentService::record(['direction' => 'outbound', 'method' => 'cash', 'supplier_id' => $sup->id, 'amount' => 1190,
            'payment_date' => '2026-03-15'], $this->admin);

        $assetId = $this->api()->postJson('/api/v1/assets', ['name' => 'Ordinateur', 'acquisition_date' => '2026-04-01',
            'acquisition_cost' => 3600, 'useful_life_months' => 36, 'funding' => 'bank'])->assertCreated()->json('id');
        AssetService::depreciate(\App\Models\FixedAsset::find($assetId), '2026-04-01', $this->admin);   // 100
    }

    public function test_balance_sheet_balances_and_classifies(): void
    {
        $this->firstHalf2026();
        $b = $this->api()->getJson('/api/v1/statements/balance-sheet?as_of=2026-06-30')->assertOk()->json();

        $this->assertEqualsWithDelta(0, $b['difference'], 0.001);
        $this->assertEqualsWithDelta(1400, $b['liabilities']['result']['amount'], 0.001);        // 2 000 − 500 − 100
        $this->assertEqualsWithDelta(3500, $b['assets']['tangible']['amount'], 0.001);            // 3 600 − 100
        $this->assertEqualsWithDelta(500, $b['assets']['inventories']['amount'], 0.001);
        $this->assertEqualsWithDelta(380, $b['assets']['receivables']['amount'], 0.001);
        $this->assertEqualsWithDelta(190, $b['assets']['other_current_assets']['amount'], 0.001); // TVA déductible
        $this->assertEqualsWithDelta(12210, $b['assets']['cash']['amount'], 0.001);
        $this->assertEqualsWithDelta(10000, $b['liabilities']['capital']['amount'], 0.001);
        $this->assertEqualsWithDelta(5000, $b['liabilities']['loans']['amount'], 0.001);
        $this->assertEqualsWithDelta(380, $b['liabilities']['other_current_liabilities']['amount'], 0.001);  // TVA collectée
        $this->assertEqualsWithDelta(16780, $b['total_assets'], 0.001);   // = 10 000 + 1 400 + 5 000 + 380

        $this->api()->get('/api/v1/statements/balance-sheet?as_of=2026-06-30&export=pdf')->assertOk();
    }

    public function test_cash_flow_explains_the_change_in_cash(): void
    {
        $this->firstHalf2026();
        $c = $this->api()->getJson('/api/v1/statements/cash-flow?from=2026-01-01&to=2026-06-30')->assertOk()->json();
        $this->assertEqualsWithDelta(12210, $c['net_change'], 0.001);
        $this->assertEqualsWithDelta(0, $c['difference'], 0.001);
        $this->assertEqualsWithDelta(-3600, $c['investing']['total'], 0.001);
        $this->assertEqualsWithDelta(15000, $c['financing']['total'], 0.001);
        $this->assertEqualsWithDelta(1400, $c['operating']['result'], 0.001);
        $this->api()->get('/api/v1/statements/cash-flow?from=2026-01-01&to=2026-06-30&export=pdf')->assertOk();
    }

    public function test_ledgers_journals_and_lettrage(): void
    {
        $this->firstHalf2026();
        $gl = $this->api()->getJson('/api/v1/statements/general-ledger?from=2026-01-01&to=2026-06-30&account='.AccountMap::code('receivable')
            .'&partner_type=customer&partner_id='.$this->customer->id)->assertOk()->json('accounts.0');
        $this->assertCount(2, $gl['lines']);                     // sale 2 380, payment 2 000
        $this->assertEqualsWithDelta(380, $gl['closing'], 0.001);
        $this->api()->get('/api/v1/statements/general-ledger?from=2026-01-01&to=2026-06-30&export=csv')->assertOk();
        $this->api()->get('/api/v1/statements/general-ledger?from=2026-01-01&to=2026-06-30&export=pdf')->assertOk();

        $vt = collect($this->api()->getJson('/api/v1/statements/journals?from=2026-01-01&to=2026-06-30')->json('journals'))->firstWhere('code', 'VT');
        $this->assertEqualsWithDelta($vt['total_debit'], $vt['total_credit'], 0.001);
        $this->api()->get('/api/v1/statements/journals?from=2026-01-01&to=2026-06-30&export=pdf')->assertOk();

        // Lettrage: 2 380 against 2 000 does not balance…
        $lines = $this->api()->getJson("/api/v1/lettering/customer/{$this->customer->id}/lines")->json('results');
        $this->api()->postJson('/api/v1/lettering/letter', ['line_ids' => array_column($lines, 'id')])->assertStatus(422);
        $this->api()->postJson("/api/v1/lettering/customer/{$this->customer->id}/auto")->assertOk()->assertJsonPath('matches', 0);
        // …until the rest is paid.
        PaymentService::record(['direction' => 'inbound', 'method' => 'cash', 'customer_id' => $this->customer->id, 'amount' => 380,
            'payment_date' => '2026-06-20'], $this->admin);
        $this->api()->postJson("/api/v1/lettering/customer/{$this->customer->id}/auto")->assertOk()->assertJsonPath('matches', 1);
        $this->assertSame([], $this->api()->getJson("/api/v1/lettering/customer/{$this->customer->id}/lines")->json('results'));
        $this->assertSame(3, DB::table('journal_entry_lines')->where('lettering', 'A')->count());
        $this->api()->deleteJson("/api/v1/lettering/customer/{$this->customer->id}/A")->assertOk()->assertJsonPath('cleared', 3);
    }

    public function test_year_end_closing_and_result_allocation(): void
    {
        $this->entry('2025-06-01', [[AccountMap::code('bank'), 'debit', 1000], [AccountMap::code('revenue'), 'credit', 1000]]);
        $this->entry('2025-07-01', [['6000', 'debit', 300], [AccountMap::code('bank'), 'credit', 300]]);
        $fy = FiscalYear::where('name', '2025')->first();

        $this->api()->patchJson("/api/v1/admin/fiscal-years/{$fy->id}", ['status' => 'closed'])->assertOk()->assertJsonPath('status', 'closed');
        $bal = fn ($code) => (float) DB::table('journal_entry_lines')->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('accounts.code', $code)->sum(DB::raw('debit - credit'));
        $this->assertEqualsWithDelta(0, $bal(AccountMap::code('revenue')), 0.001);
        $this->assertEqualsWithDelta(-700, $bal('13'), 0.001);

        // Closed: nothing more on 2025, but its income statement still reads 700.
        $this->expectExceptionOnPost('2025-08-01');
        $this->assertEqualsWithDelta(700, AccountingService::incomeStatement('2025-01-01', '2025-12-31')['net_profit'], 0.001);

        $b = $this->api()->getJson('/api/v1/statements/balance-sheet?as_of=2026-06-30')->json();
        $this->assertEqualsWithDelta(700, $b['liabilities']['result_pending']['amount'], 0.001);
        $this->assertEqualsWithDelta(0, $b['liabilities']['result']['amount'], 0.001);
        $this->assertEqualsWithDelta(0, $b['difference'], 0.001);

        $this->api()->postJson("/api/v1/fiscal-years/{$fy->id}/allocate", ['reserves' => 100, 'dividends' => 200, 'date' => '2026-05-01'])->assertOk();
        $this->assertEqualsWithDelta(0, $bal('13'), 0.001);
        $this->assertEqualsWithDelta(-100, $bal('11'), 0.001);
        $this->assertEqualsWithDelta(-200, $bal('457'), 0.001);
        $this->assertEqualsWithDelta(-400, $bal('12'), 0.001);   // report à nouveau
        $this->api()->patchJson("/api/v1/admin/fiscal-years/{$fy->id}", ['status' => 'open'])->assertStatus(422);
    }

    private function expectExceptionOnPost(string $date): void
    {
        try {
            $this->entry($date, [[AccountMap::code('bank'), 'debit', 1], [AccountMap::code('revenue'), 'credit', 1]]);
            $this->fail('Posting into a closed year should be refused.');
        } catch (\App\Exceptions\InvalidTransition $e) {
            $this->assertStringContainsString('closed', $e->getMessage());
        }
    }
}
