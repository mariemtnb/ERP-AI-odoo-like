<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\JournalEntry;
use App\Models\PosClosure;
use App\Models\PosIncident;
use App\Models\PosOrder;
use App\Models\PosSession;
use App\Models\PosTicket;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Pos\FiscalDataModule;
use App\Services\Pos\RegisterService;
use App\Services\PosService;
use App\Services\StockService;
use App\Services\VatService;
use App\Support\AccountMap;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Register journal, refunds, closings and breakdowns (décret 2019-1126). */
class PosRegisterTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $cashier;

    private Product $coffee;

    private Product $cake;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->travelTo('2026-07-10 10:00:00');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->cashier = User::create(['email' => 'c@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->coffee = Product::create(['sku' => 'CAF', 'name' => 'Café', 'sale_price' => 2.14, 'cost_price' => 0.5, 'tax_rate' => 7]);
        $this->cake = Product::create(['sku' => 'GAT', 'name' => 'Gâteau', 'sale_price' => 5.95, 'cost_price' => 2, 'tax_rate' => 19]);
        foreach ([$this->coffee, $this->cake] as $p) {
            StockService::recordMovement(productId: $p->id, movementType: StockMovement::TYPE_IN, quantity: 100, user: $this->manager, reason: 'seed');
        }
        PosService::openSession($this->cashier, 50);
    }

    private function sell(array $lines, float $cash, array $extra = [])
    {
        return $this->actingAs($this->cashier, 'api')->postJson('/api/v1/pos/orders', $extra + [
            'lines' => array_map(fn ($l) => ['product' => $l[0]->id, 'quantity' => $l[1]], $lines),
            'payments' => [['method' => 'cash', 'amount' => $cash]],
        ]);
    }

    private function refund(int $order, array $body = [])
    {
        return $this->actingAs($this->manager, 'api')->postJson("/api/v1/pos/orders/{$order}/refund", $body + ['method' => 'cash', 'reason' => 'Erreur de commande']);
    }

    public function test_every_sale_gets_a_numbered_ticket_with_the_mandatory_content(): void
    {
        CompanyProfile::current()->update(['legal_name' => 'Café Test SARL', 'trade_name' => 'Le Test', 'tax_id' => '1234567A', 'pos_register_id' => 'CR-1']);
        $this->sell([[$this->coffee, 2], [$this->cake, 1]], 20)->assertCreated()
            ->assertJsonPath('ticket.number', '00000001')->assertJsonPath('ticket.operation', 'sale')->assertJsonPath('ticket.signed', false);

        $c = PosTicket::first()->content();
        $this->assertSame('Le Test', $c['company']['trade_name']);
        $this->assertSame('CR-1', $c['register']);
        $this->assertSame(['2.000', '4.000'], [$c['lines'][0]['unit_ht'], $c['lines'][0]['ht']]);
        $this->assertSame([['rate' => '7.000', 'base' => '4.000', 'amount' => '0.280'], ['rate' => '19.000', 'base' => '5.000', 'amount' => '0.950']], $c['taxes']);
        $this->assertSame(['9.000', '10.230', '20.000', '9.770'], [$c['total_ht'], $c['total'], $c['paid'], $c['change']]);
        $this->assertNull($c['fiscal']);
        $this->assertTrue(RegisterService::verify()['ok']);
    }

    public function test_the_database_refuses_changes_and_verify_finds_tampering(): void
    {
        $this->sell([[$this->coffee, 1]], 5)->assertCreated();
        $this->sell([[$this->coffee, 2]], 5)->assertCreated();
        foreach ([fn () => DB::table('pos_tickets')->where('seq', 1)->update(['total' => 1]), fn () => DB::table('pos_tickets')->where('seq', 1)->delete()] as $attack) {
            try {
                DB::transaction($attack);
                $this->fail('The journal accepted a change.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('cannot be changed', $e->getMessage());
            }
        }

        // Someone with full control of the database removes the protection: the chain still tells.
        foreach (['UPDATE', 'DELETE'] as $op) {
            DB::unprepared("DROP TRIGGER pos_tickets_no_{$op}");
        }
        $payload = PosTicket::where('seq', 1)->value('payload');
        DB::table('pos_tickets')->where('seq', 1)->update(['payload' => str_replace('2.140', '1.140', $payload)]);
        $this->actingAs($this->manager, 'api')->getJson('/api/v1/pos/journal/verify')->assertOk()->assertJsonPath('ok', false);
        DB::table('pos_tickets')->where('seq', 1)->update(['payload' => $payload]);
        $this->assertTrue(RegisterService::verify()['ok']);

        DB::table('pos_orders')->where('id', PosTicket::where('seq', 2)->value('pos_order_id'))->update(['total_amount' => 1]);
        $this->assertStringContainsString('sale it refers to', RegisterService::verify()['problems'][0]);
        DB::table('pos_tickets')->where('seq', 1)->delete();
        $this->assertStringContainsString('missing', RegisterService::verify()['problems'][0]);
    }

    public function test_refunds_are_opposite_tickets_and_reach_tva_stock_ledger_and_drawer(): void
    {
        $order = $this->sell([[$this->coffee, 3], [$this->cake, 1]], 20)->json();   // 12.370
        $line = $order['lines'][0]['id'];

        $this->actingAs($this->cashier, 'api')->postJson("/api/v1/pos/orders/{$order['id']}/refund", ['method' => 'cash', 'reason' => 'x'])->assertForbidden();
        $this->refund($order['id'], ['reason' => ''])->assertStatus(422);
        $this->refund($order['id'], ['lines' => [['line' => $line, 'quantity' => 4]]])->assertStatus(409);
        $this->refund($order['id'], ['lines' => [['line' => $line, 'quantity' => 1]]])->assertCreated()
            ->assertJsonPath('total_amount', '-2.140')->assertJsonPath('ticket.operation', 'refund')->assertJsonPath('ticket.original_number', '00000001');
        $this->assertEqualsWithDelta(98, (float) $this->coffee->refresh()->quantity_in_stock, 0.001);

        $this->refund($order['id'])->assertCreated()->assertJsonPath('total_amount', '-10.230');   // everything left
        $this->refund($order['id'])->assertStatus(409);
        $this->refund(PosOrder::latest('id')->first()->id)->assertStatus(409);

        $this->assertEqualsWithDelta(100, (float) $this->coffee->refresh()->quantity_in_stock, 0.001);
        $this->assertEqualsWithDelta(100, (float) $this->cake->refresh()->quantity_in_stock, 0.001);
        $v = VatService::forPeriod('2026-07-01', '2026-07-31');
        $this->assertEqualsWithDelta(0, $v['output_vat'], 0.0005);
        $this->assertEqualsWithDelta(0, $v['pos']['gross'], 0.0005);
        // The three entries cancel out on every account.
        foreach (JournalEntry::with('lines')->where('reference_type', 'pos')->get()->flatMap->lines->groupBy('account_id') as $lines) {
            $this->assertEqualsWithDelta(0, $lines->sum('debit') - $lines->sum('credit'), 0.0005);
        }
        // Drawer: float only, the change and the refunds having left it.
        $closed = PosService::closeSession(PosSession::first(), 50);
        $this->assertSame('50.000', $closed->expected_cash);
        $this->assertTrue(RegisterService::verify()['ok']);
    }

    public function test_change_handed_back_is_not_expected_in_the_drawer(): void
    {
        $this->sell([[$this->coffee, 1]], 20)->assertCreated();
        $this->assertSame('52.140', PosService::closeSession(PosSession::first(), 52.14)->expected_cash);
    }

    public function test_training_and_proforma_tickets_move_nothing(): void
    {
        $this->sell([[$this->coffee, 2]], 5, ['mode' => 'training'])->assertCreated()->assertJsonPath('ticket.operation', 'training');
        $this->actingAs($this->cashier, 'api')->postJson('/api/v1/pos/orders', ['mode' => 'proforma', 'lines' => [['product' => $this->coffee->id, 'quantity' => 2]]])
            ->assertCreated()->assertJsonPath('ticket.kind', 'proforma')->assertJsonPath('ticket.total', '4.280');
        $this->actingAs($this->cashier, 'api')->postJson('/api/v1/pos/orders', ['lines' => [['product' => $this->coffee->id, 'quantity' => 2]]])->assertStatus(422);

        $this->assertSame(0, PosOrder::count());
        $this->assertSame(0, JournalEntry::where('reference_type', 'pos')->count());
        $this->assertEqualsWithDelta(100, (float) $this->coffee->refresh()->quantity_in_stock, 0.001);
        $r = RegisterService::close($this->manager)->first()->content();
        $this->assertSame([0, 1, 1, '0.000'], [$r['counts']['sales'], $r['counts']['training'], $r['counts']['proforma'], $r['net']]);
    }

    public function test_the_original_prints_once_then_copies_have_their_own_number(): void
    {
        $id = $this->sell([[$this->cake, 1]], 10)->json('ticket.id');
        $this->post("/api/v1/pos/tickets/{$id}/print")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->postJson("/api/v1/pos/tickets/{$id}/print")->assertStatus(409);
        $copy = $this->postJson("/api/v1/pos/tickets/{$id}/copy")->assertCreated()
            ->assertJsonPath('number', '00000002')->assertJsonPath('kind', 'copy')->assertJsonPath('original_number', '00000001')->json('id');
        $this->post("/api/v1/pos/tickets/{$copy}/print")->assertOk();
        $this->postJson("/api/v1/pos/tickets/{$copy}/copy")->assertStatus(409);

        // Another cashier has no access to it.
        $other = User::create(['email' => 'o@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->actingAs($other, 'api')->postJson("/api/v1/pos/tickets/{$id}/copy")->assertForbidden();
        $this->actingAs($other, 'api')->getJson('/api/v1/pos/tickets')->assertJsonPath('count', 0);
        $this->actingAs($this->manager, 'api')->getJson('/api/v1/pos/tickets')->assertJsonPath('count', 2)->assertJsonPath('results.1.printed', true);
    }

    public function test_daily_closings_split_by_day_chain_and_keep_a_running_total(): void
    {
        $order = $this->sell([[$this->coffee, 2]], 10)->json('id');
        $this->refund($order, ['lines' => [['line' => PosOrder::find($order)->lines[0]->id, 'quantity' => 1]]])->assertCreated();
        $this->travelTo('2026-07-11 09:00:00');
        $this->sell([[$this->cake, 1]], 5.95)->assertCreated();

        // The night job only closes days that are over.
        $this->artisan('pos:close-days')->assertSuccessful();
        $this->assertSame(1, PosClosure::count());
        $first = PosClosure::first();
        $r = $first->content();
        $this->assertSame('2026-07-10', $first->business_date->toDateString());
        $this->assertNull($first->user_id);
        $this->assertSame(['4.280', '-2.140', '2.140'], [$r['sales'], $r['refunds'], $r['net']]);
        $this->assertSame([['method' => 'cash', 'amount' => '2.140']], $r['payments']);

        $api = $this->actingAs($this->manager, 'api');
        $api->postJson('/api/v1/pos/closures')->assertCreated()->assertJsonPath('results.0.report.perpetual_total', '8.090');
        $api->postJson('/api/v1/pos/closures')->assertStatus(409);
        $api->get("/api/v1/pos/closures/{$first->id}/pdf")->assertOk();
        $this->assertTrue(RegisterService::verify()['ok']);
        $csv = $api->get('/api/v1/pos/journal/export?from=2026-07-10&to=2026-07-11')->assertOk()->streamedContent();
        $this->assertSame(4, substr_count($csv, "\n"));
        $this->actingAs($this->cashier, 'api')->getJson('/api/v1/pos/closures')->assertForbidden();
    }

    public function test_a_ticket_after_midnight_in_tunisia_belongs_to_the_new_day(): void
    {
        $this->travelTo('2026-07-10 22:59:00');   // 23:59 in Tunis
        $this->sell([[$this->coffee, 1]], 5)->assertCreated();
        $this->travelTo('2026-07-10 23:02:00');   // 00:02 on the 11th in Tunis
        $this->sell([[$this->coffee, 1]], 5)->assertCreated();
        $this->assertSame('2026-07-11 00:02:00', PosTicket::where('seq', 2)->first()->content()['issued_at']);

        $this->actingAs($this->manager, 'api')->getJson('/api/v1/pos/tickets?date=2026-07-11')->assertJsonPath('count', 1);
        $this->artisan('pos:close-days')->assertSuccessful();
        $this->assertSame([1, 1], [PosClosure::count(), (int) PosClosure::first()->last_ticket]);
        $this->assertSame('2026-07-10', PosClosure::first()->business_date->toDateString());
        $this->assertTrue(RegisterService::verify()['ok']);
    }

    public function test_on_site_mode_locks_catalogue_prices_and_reports_the_obligation(): void
    {
        $line = fn (array $x) => ['lines' => [['product' => $this->coffee->id, 'quantity' => 1] + $x], 'payments' => [['method' => 'cash', 'amount' => 5]]];
        $api = $this->actingAs($this->cashier, 'api');
        $api->postJson('/api/v1/pos/orders', $line(['unit_price' => 1]))->assertCreated();     // free price outside on-site consumption

        CompanyProfile::current()->update(['pos_onsite' => true, 'pos_onsite_category' => 'company']);
        $api->postJson('/api/v1/pos/orders', $line(['unit_price' => 1]))->assertStatus(409);
        $api->postJson('/api/v1/pos/orders', $line(['tax_rate' => 0]))->assertStatus(409);
        $api->postJson('/api/v1/pos/orders', $line(['unit_price' => 2.14, 'discount_pct' => 10]))->assertCreated();

        $this->actingAs($this->manager, 'api')->getJson('/api/v1/pos/register')->assertOk()
            ->assertJsonPath('mandatory', true)->assertJsonPath('deadline', '2026-07-01')->assertJsonPath('module_connected', false)->assertJsonPath('unclosed_tickets', 2);
        CompanyProfile::current()->update(['pos_onsite_category' => 'person_real']);
        $this->actingAs($this->manager, 'api')->getJson('/api/v1/pos/register')->assertJsonPath('mandatory', false);
    }

    public function test_a_connected_module_signs_and_its_refusal_blocks_the_sale(): void
    {
        $module = new class implements FiscalDataModule
        {
            public bool $down = false;

            public function connected(): bool
            {
                return true;
            }

            public function sign(array $ticket): ?array
            {
                if ($this->down) {
                    throw new \App\Exceptions\InvalidTransition('The fiscal module is not synchronised.');
                }

                return ['imdf' => 'TEST', 'reference' => "R{$ticket['seq']}", 'mode' => 'ONLINE', 'qr' => "ONLINE;R{$ticket['seq']}"];
            }
        };
        $this->app->instance(FiscalDataModule::class, $module);
        $id = $this->sell([[$this->coffee, 1]], 5)->assertCreated()->assertJsonPath('ticket.signed', true)->json('ticket.id');
        $this->post("/api/v1/pos/tickets/{$id}/print")->assertOk();
        // A copy is signed for itself, not with the original's signature.
        $this->postJson("/api/v1/pos/tickets/{$id}/copy")->assertCreated();
        $this->assertSame('R2', PosTicket::where('seq', 2)->first()->content()['fiscal']['reference']);

        $module->down = true;
        $this->sell([[$this->coffee, 1]], 5)->assertStatus(409);
        $this->assertSame([1, 2], [PosOrder::count(), PosTicket::count()]);
        $this->assertEqualsWithDelta(99, (float) $this->coffee->refresh()->quantity_in_stock, 0.001);
    }

    public function test_breakdowns_count_towards_three_and_ten_days(): void
    {
        $api = $this->actingAs($this->manager, 'api');
        $id = $api->postJson('/api/v1/pos/incidents', ['started_at' => '2026-07-06 10:00:00', 'description' => 'Réseau coupé'])
            ->assertCreated()->assertJsonPath('days', 4)->assertJsonPath('too_long', true)->json('id');
        $api->getJson('/api/v1/pos/register')->assertJsonPath('incident_days', 4)->assertJsonPath('open_incident.id', $id);
        $api->patchJson("/api/v1/pos/incidents/{$id}", ['ended_at' => '2026-07-05 10:00:00'])->assertStatus(422);
        $api->patchJson("/api/v1/pos/incidents/{$id}", ['ended_at' => '2026-07-07 09:00:00', 'declared_at' => '2026-07-06 11:00:00'])
            ->assertOk()->assertJsonPath('days', 1)->assertJsonPath('too_long', false);
        // A time sent in UTC is stored in the application's time.
        $utc = $api->postJson('/api/v1/pos/incidents', ['started_at' => now()->subHour()->utc()->toISOString(), 'description' => 'y'])->assertCreated()->json('id');
        $this->assertSame('09:00', PosIncident::find($utc)->started_at->format('H:i'));
        PosIncident::destroy($utc);
        // Only this year's part of a breakdown over New Year counts.
        PosIncident::create(['started_at' => '2025-12-30 00:00:00', 'ended_at' => '2026-01-02 00:00:00', 'description' => 'x']);
        $api->getJson('/api/v1/pos/register')->assertJsonPath('incident_days', 2)->assertJsonPath('open_incident', null);
    }
}
