<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\User;
use App\Support\PrintLang;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Documents print in French, in Arabic, or in both. */
class PrintLanguageTest extends TestCase
{
    use RefreshDatabase;

    public function test_label_in_each_language(): void
    {
        $this->assertSame('Date', PrintLang::using('fr', fn () => PrintLang::text('Date')));
        $arabic = PrintLang::using('ar', fn () => PrintLang::text('Date'));
        $this->assertMatchesRegularExpression('/^\P{Latin}+$/u', $arabic);
        $both = PrintLang::using('both', fn () => PrintLang::html('Date'));
        $this->assertStringContainsString('Date', $both);
        $this->assertStringContainsString($arabic, $both);
        $this->assertSame('fr', PrintLang::current());
    }

    public function test_every_label_of_the_documents_has_an_arabic_version(): void
    {
        $missing = [];
        foreach (glob(resource_path('views/reports/*.blade.php')) as $file) {
            preg_match_all("/@tb?\\('((?:[^'\\\\]|\\\\.)*)'/u", file_get_contents($file), $m);
            foreach ($m[1] as $label) {
                $label = stripslashes($label);
                if (preg_match('/\p{L}/u', $label) && ! isset(PrintLang::dictionary()[$label])) {
                    $missing[] = basename($file).': '.$label;
                }
            }
        }
        $this->assertSame([], $missing);
    }

    public function test_quote_prints_in_the_chosen_language(): void
    {
        $seller = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $p = Product::create(['sku' => 'P1', 'name' => 'Chaise', 'sale_price' => 50, 'cost_price' => 20, 'unit' => 'pcs']);
        $s = Sale::create(['number' => 'SO-1', 'customer_id' => Customer::create(['name' => 'شركة النور'])->id, 'sale_date' => '2026-03-05', 'created_by' => $seller->id]);
        SaleLine::create(['sale_id' => $s->id, 'product_id' => $p->id, 'quantity' => 2, 'unit_price' => 50]);
        $s->load('lines')->recomputeTotal();

        $sizes = [];
        foreach (['fr', 'ar', 'both', 'xx'] as $lang) {
            $pdf = $this->actingAs($seller, 'api')->get("/api/v1/sales/{$s->id}/quote?print_lang={$lang}")->assertOk()->getContent();
            $this->assertStringStartsWith('%PDF', $pdf);
            $sizes[$lang] = strlen($pdf);
        }
        $this->assertNotSame($sizes['fr'], $sizes['ar']);
        $this->assertGreaterThan($sizes['fr'], $sizes['both']);
        $this->assertEqualsWithDelta($sizes['fr'], $sizes['xx'], 50);   // unknown: French
    }
}
