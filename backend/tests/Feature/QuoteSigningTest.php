<?php

namespace Tests\Feature;

use App\Mail\SaleDocumentMail;
use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\Notification;
use App\Models\Product;
use App\Models\QuoteResponse;
use App\Models\Sale;
use App\Models\User;
use App\Services\QuoteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Customers accept and sign, or refuse, a quote on their link. */
class QuoteSigningTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;
    private User $manager;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->seller = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->product = Product::create(['sku' => 'P1', 'name' => 'Chaise', 'sale_price' => 50, 'cost_price' => 20, 'unit' => 'pcs']);
        \App\Services\StockService::recordMovement(productId: $this->product->id, movementType: 'in', quantity: 10, user: $this->manager, reason: 'Opening');
    }

    /** A quote made by the seller and shared; returns [sale, token, hash]. */
    private function quote(float $qty = 2, array $share = []): array
    {
        $customer = Customer::create(['name' => 'Ahmed', 'email' => 'a@example.com']);
        $id = $this->actingAs($this->seller, 'api')->postJson('/api/v1/sales', [
            'customer' => $customer->id, 'sale_date' => now()->toDateString(),
            'lines' => [['product' => $this->product->id, 'quantity' => $qty, 'unit_price' => 50]],
        ])->assertCreated()->json('id');
        $this->postJson("/api/v1/sales/{$id}/share", $share)->assertOk()->assertJsonPath('sale.quote_state', 'sent');
        $sale = Sale::find($id);
        auth('api')->forgetUser();

        return [$sale, $sale->portal_token, $this->getJson("/api/v1/portal/sales/{$sale->portal_token}")->json('quote.hash')];
    }

    private static function drawing(): string
    {
        $im = imagecreatetruecolor(300, 100);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        imageline($im, 10, 80, 280, 20, imagecolorallocate($im, 0, 0, 0));
        ob_start();
        imagepng($im);

        return 'data:image/png;base64,'.base64_encode(ob_get_clean());
    }

    public function test_a_customer_signs_and_a_frozen_copy_is_kept(): void
    {
        [$sale, $token, $hash] = $this->quote();
        $this->assertSame(now('Africa/Tunis')->addDays(30)->toDateString(), $sale->quote_valid_until->toDateString());

        $this->postJson("/api/v1/portal/sales/{$token}/accept", [
            'name' => 'Ahmed Ben Ali', 'role' => 'Gérant', 'consent' => true, 'signature' => self::drawing(), 'hash' => $hash,
        ])->assertOk()->assertJsonPath('quote.state', 'accepted')->assertJsonPath('quote.response.name', 'Ahmed Ben Ali')
            ->assertJsonMissingPath('quote.response.ip');

        $r = QuoteResponse::sole();
        $this->assertSame('100.000', (string) $r->total_amount);
        $this->assertNotSame('', $r->ip);
        $pdf = Storage::disk('local')->get($r->pdf_path);
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertSame($r->pdf_sha256, hash('sha256', $pdf));
        $this->assertSame($pdf, $this->get("/api/v1/portal/sales/{$token}/pdf")->assertOk()->getContent());

        // Not booked by the visitor: the team is told and confirms it.
        $this->assertSame('draft', $sale->refresh()->status);
        $this->assertEqualsCanonicalizing([$this->manager->id, $this->seller->id],
            Notification::where('type', 'quote.accepted')->pluck('user_id')->all());
        Mail::assertSent(SaleDocumentMail::class, fn ($m) => $m->kind === 'signed');

        // An altered copy is never served as the signed one.
        Storage::disk('local')->put($r->pdf_path, 'altered');
        $this->get("/api/v1/portal/sales/{$token}/pdf")->assertStatus(409);
    }

    public function test_it_is_answered_once_and_only_as_it_was_shown(): void
    {
        [$sale, $token, $hash] = $this->quote();
        $ok = ['name' => 'Ahmed', 'consent' => true, 'hash' => $hash];
        $url = "/api/v1/portal/sales/{$token}/accept";

        $this->postJson($url, ['consent' => false] + $ok)->assertStatus(422);
        $this->postJson($url, ['name' => ''] + $ok)->assertStatus(422);
        $this->postJson($url, ['signature' => 'data:image/png;base64,'.base64_encode('<svg/>')] + $ok)->assertStatus(409);

        // The price moved after the page was opened.
        $line = $sale->lines()->first();
        $line->update(['unit_price' => 60]);
        $sale->load('lines')->recomputeTotal();
        $this->postJson($url, $ok)->assertStatus(409);
        $this->assertSame(0, QuoteResponse::count());

        $ok['hash'] = $this->getJson("/api/v1/portal/sales/{$token}")->json('quote.hash');
        $this->postJson($url, $ok)->assertOk();
        $this->postJson($url, $ok)->assertStatus(409);
        $this->postJson("/api/v1/portal/sales/{$token}/refuse", ['hash' => $ok['hash']])->assertStatus(409);
        $this->postJson('/api/v1/portal/sales/not-a-token/accept', $ok)->assertNotFound();
    }

    public function test_an_expired_or_cancelled_quote_cannot_be_signed(): void
    {
        [$sale, $token] = $this->quote();
        $sale->update(['quote_valid_until' => now('Africa/Tunis')->subDay()->toDateString()]);
        $page = $this->getJson("/api/v1/portal/sales/{$token}")->assertJsonPath('quote.state', 'expired');
        $in = ['name' => 'Ahmed', 'consent' => true, 'hash' => $page->json('quote.hash')];
        $this->postJson("/api/v1/portal/sales/{$token}/accept", $in)->assertStatus(409);

        // Sharing it again renews it; the past is refused.
        $this->actingAs($this->seller, 'api')->postJson("/api/v1/sales/{$sale->id}/share", ['valid_until' => '2020-01-01'])->assertStatus(422);
        $this->postJson("/api/v1/sales/{$sale->id}/share")->assertOk()->assertJsonPath('sale.quote_state', 'sent');

        $this->postJson("/api/v1/sales/{$sale->id}/cancel")->assertOk();
        $in['hash'] = QuoteService::contentHash($sale->refresh()->load('lines'));
        $this->postJson("/api/v1/portal/sales/{$token}/accept", $in)->assertStatus(409);
        $this->postJson("/api/v1/sales/{$sale->id}/share")->assertStatus(409);
    }

    public function test_a_refusal_gives_its_reason_and_can_be_reopened(): void
    {
        [$sale, $token, $hash] = $this->quote();
        $this->postJson("/api/v1/portal/sales/{$token}/refuse", ['reason' => 'Trop cher', 'hash' => $hash])
            ->assertOk()->assertJsonPath('quote.state', 'refused');
        $this->assertStringContainsString('Trop cher', Notification::where('type', 'quote.refused')->first()->body);

        $this->actingAs($this->seller, 'api')->postJson("/api/v1/sales/{$sale->id}/share")->assertOk()->assertJsonPath('sale.quote_state', 'refused');
        $this->postJson("/api/v1/sales/{$sale->id}/share", ['reopen' => true])->assertOk()->assertJsonPath('sale.quote_state', 'sent');
        $this->assertSame(1, QuoteResponse::whereNotNull('superseded_at')->count());

        $hash = $this->getJson("/api/v1/portal/sales/{$token}")->json('quote.hash');
        $this->postJson("/api/v1/portal/sales/{$token}/accept", ['name' => 'Ahmed', 'consent' => true, 'hash' => $hash])->assertOk();
        // A signature is not something staff can wipe.
        $this->postJson("/api/v1/sales/{$sale->id}/share", ['reopen' => true])->assertOk()->assertJsonPath('sale.quote_state', 'accepted');
    }

    public function test_an_accepted_quote_is_dated_when_it_becomes_a_sale(): void
    {
        [$sale, $token, $hash] = $this->quote();
        $sale->update(['sale_date' => now()->subMonths(2)->toDateString()]);
        $this->postJson("/api/v1/portal/sales/{$token}/accept", ['name' => 'Ahmed', 'consent' => true, 'hash' => $hash])->assertOk();

        $this->actingAs($this->seller, 'api')->postJson("/api/v1/sales/{$sale->id}/confirm")->assertOk()
            ->assertJsonPath('status', 'confirmed')->assertJsonPath('sale_date', now('Africa/Tunis')->toDateString())
            ->assertJsonPath('quote_state', 'accepted');
        // The signed quote is still the one served.
        $this->assertSame(Storage::disk('local')->get(QuoteResponse::sole()->pdf_path), $this->get("/api/v1/sales/{$sale->id}/quote")->getContent());
    }

    public function test_automatic_confirmation_is_optional_and_never_loses_a_signature(): void
    {
        CompanyProfile::current()->update(['quote_auto_confirm' => true]);
        [$sale, $token, $hash] = $this->quote();
        $this->postJson("/api/v1/portal/sales/{$token}/accept", ['name' => 'Ahmed', 'consent' => true, 'hash' => $hash])
            ->assertOk()->assertJsonPath('status', 'confirmed');
        $this->assertEqualsWithDelta(8, (float) $this->product->refresh()->quantity_in_stock, 0.001);

        // More than there is in stock: signed, left to the team, with the reason.
        [$big, $token, $hash] = $this->quote(500);
        $this->postJson("/api/v1/portal/sales/{$token}/accept", ['name' => 'Ahmed', 'consent' => true, 'hash' => $hash])
            ->assertOk()->assertJsonPath('status', 'draft')->assertJsonPath('quote.state', 'accepted');
        $this->assertStringContainsString("n'a pas pu être confirmée", Notification::where('subject_id', $big->id)->first()->body);
    }

    public function test_emailing_a_quote_uses_the_company_language_and_is_honest_about_sending(): void
    {
        CompanyProfile::current()->update(['locale' => 'fr']);
        [$sale] = $this->quote();
        $this->actingAs($this->seller, 'api')->postJson("/api/v1/sales/{$sale->id}/email")->assertOk()->assertJsonPath('sent', true);
        Mail::assertSent(SaleDocumentMail::class, function ($m) {
            $this->assertStringContainsString('Voir et signer le devis', $m->render());

            return $m->kind === 'quote' && $m->envelope()->subject === "Devis {$m->sale->number}";
        });

        config(['mail.default' => 'log']); // written to a file: the customer gets nothing
        $this->postJson("/api/v1/sales/{$sale->id}/email")->assertOk()->assertJsonPath('sent', false);
    }

    public function test_the_demo_payment_gateway_never_faces_real_customers(): void
    {
        [$sale, $token, $hash] = $this->quote();
        $this->getJson("/api/v1/portal/sales/{$token}")->assertJsonPath('can_pay', false); // not accepted yet
        $this->postJson("/api/v1/portal/sales/{$token}/accept", ['name' => 'Ahmed', 'consent' => true, 'hash' => $hash])->assertOk()->assertJsonPath('can_pay', true);
        [$payment] = \App\Services\OnlinePaymentService::initiate($sale->refresh());

        $this->app['env'] = 'production';
        $this->getJson("/api/v1/portal/sales/{$token}")->assertJsonPath('can_pay', false);
        $this->postJson("/api/v1/portal/sales/{$token}/pay")->assertStatus(409);
        $this->postJson("/api/v1/portal/pay/{$payment->token}/confirm")->assertStatus(409);
        $this->app['env'] = 'testing';
        $this->assertSame('pending', $payment->refresh()->status);
    }
}
