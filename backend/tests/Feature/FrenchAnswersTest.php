<?php

namespace Tests\Feature;

use App\Http\Middleware\SpeakUserLanguage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** With the screen in French, what the server answers is in French too. */
class FrenchAnswersTest extends TestCase
{
    use RefreshDatabase;

    public function test_refusals_and_checks_are_in_french_only_when_asked(): void
    {
        $this->actingAs(User::create(['email' => 'a@t.t', 'password' => 'x', 'role' => 'admin']), 'api');
        $fr = ['Accept-Language' => 'fr'];

        $this->postJson('/api/v1/products', [], $fr)->assertStatus(400)->assertJsonFragment(['sku' => ['Ce champ est obligatoire.']]);
        app()->setLocale('en');
        $this->postJson('/api/v1/products', [], ['Accept-Language' => 'en'])->assertJsonFragment(['sku' => ['This field is required.']]);
        // Laravel's own checks, with the field named as on the screen.
        $this->postJson('/api/v1/products', ['sku' => 'A', 'name' => 'A', 'cost_price' => -1], $fr)->assertStatus(422)->assertJsonFragment(['cost_price' => ["Le champ « prix d'achat » doit être au moins 0."]]);
        $this->getJson('/api/v1/sales/999999', $fr)->assertNotFound()->assertJsonMissing(['message' => 'Not Found']);
    }

    public function test_texts_with_varying_parts(): void
    {
        $t = fn (string $s, string $b = 'answers') => SpeakUserLanguage::translate($s, $b);
        $this->assertSame('Stock insuffisant pour HW-1 : demandé 5, disponible 2', $t('Insufficient stock for HW-1: requested 5, available 2'));
        $this->assertSame('Seule une vente en brouillon peut être confirmée (état : confirmé).', $t('Only draft sales can be confirmed (status: confirmed).'));
        $this->assertSame('Contrôle du crédit : Le crédit de ce client est bloqué. 12.000 TND en retard de plus de 3 jour(s).', $t('Credit control: Customer is on credit hold. 12.000 TND overdue for more than 3 day(s).'));
        $this->assertSame('Vente SO-2026-0001', $t('Sale SO-2026-0001', 'records'));
        // What a person typed is never rewritten.
        $this->assertNull($t('Sale of old chairs', 'records'));
    }

    public function test_every_french_text_keeps_its_varying_parts(): void
    {
        foreach (['answers', 'records'] as $book) {
            foreach (require lang_path("fr/{$book}.php") as $en => $fr) {
                preg_match_all('/\{\w\}/', $en, $a);
                preg_match_all('/\{\w\}/', $fr, $b);
                $this->assertSame([], array_diff($b[0], $a[0]), $en);
            }
        }
    }
}
