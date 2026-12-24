<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Support\Barcode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Product barcodes: rules, lookup, internal codes, labels. */
class BarcodeTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $role = 'manager'): static
    {
        return $this->actingAs(User::firstOrCreate(['email' => "{$role}@t.t"], ['password' => 'x', 'role' => $role]), 'api');
    }

    public function test_encoding(): void
    {
        $this->assertTrue(Barcode::isEan13('4006381333931'));
        $this->assertSame(1, Barcode::checkDigit('400638133393'));
        // Reference pattern of 4006381333931.
        $this->assertSame('101'.'0001101'.'0100111'.'0101111'.'0111101'.'0001001'.'0110011'.'01010'
            .'1000010'.'1000010'.'1000010'.'1110100'.'1000010'.'1100110'.'101', Barcode::modules('4006381333931'));
        // Code 128: start B, seven characters, check symbol, stop.
        $m = Barcode::modules('PJJ123C');
        $this->assertSame(11 * 9 + 13, strlen($m));
        $this->assertStringStartsWith('11010010000', $m);
        $this->assertStringEndsWith('1100011101011', $m);
        $this->assertSame(11 * 5 + 13, strlen(Barcode::modules('123456')));             // digits by pairs
        $this->assertTrue(Barcode::isEan13(Barcode::internal(42)));
    }

    public function test_barcode_on_a_product(): void
    {
        $make = fn (string $sku, ?string $code) => $this->as()->postJson('/api/v1/products', ['sku' => $sku, 'name' => $sku, 'barcode' => $code]);
        $make('A', '4006381333931')->assertCreated()->assertJsonPath('barcode', '4006381333931');
        $this->assertGreaterThanOrEqual(400, $make('B', '4006381333931')->status());     // taken
        $this->assertGreaterThanOrEqual(400, $make('B', '4006381333932')->status());     // wrong check digit
        $this->assertGreaterThanOrEqual(400, $make('B', 'é12')->status());
        $make('B', '036000291452')->assertCreated()->assertJsonPath('barcode', '0036000291452');   // UPC-A
        $make('C', '')->assertCreated()->assertJsonPath('barcode', null);
        $make('D', null)->assertCreated();                                               // several without a code

        $a = Product::where('sku', 'A')->first();
        $this->as()->patchJson("/api/v1/products/{$a->id}", ['barcode' => '4006381333931', 'name' => 'Stylo'])->assertOk();

        $this->as('employee')->getJson('/api/v1/products/lookup?code=4006381333931')->assertOk()->assertJsonPath('name', 'Stylo');
        $this->as()->getJson('/api/v1/products/lookup?code=036000291452')->assertOk()->assertJsonPath('sku', 'B');
        $this->as()->getJson('/api/v1/products/lookup?code=0036000291452')->assertOk()->assertJsonPath('sku', 'B');
        $this->as()->getJson('/api/v1/products/lookup?code=c')->assertOk()->assertJsonPath('sku', 'C');
        $a->update(['is_active' => false]);
        $this->as()->getJson('/api/v1/products/lookup?code=4006381333931')->assertNotFound();
    }

    public function test_internal_codes_and_labels(): void
    {
        $a = Product::create(['sku' => 'A', 'name' => 'Baguette', 'sale_price' => 0.25, 'barcode' => 'BOX-7']);
        $b = Product::create(['sku' => 'B', 'name' => 'خبز', 'sale_price' => 0.4]);
        $this->as()->get("/api/v1/products/labels?items={$b->id}:2")->assertStatus(422);
        $this->as()->postJson('/api/v1/products/barcodes')->assertOk()->assertJsonPath('generated', 1);
        $this->assertSame('BOX-7', $a->fresh()->barcode);
        $this->assertTrue(Barcode::isEan13($b->fresh()->barcode));

        foreach (['a4', 'roll'] as $f) {
            $pdf = $this->as()->get("/api/v1/products/labels?items={$a->id}:20,{$b->id}:6&format={$f}")->assertOk()->getContent();
            $this->assertStringStartsWith('%PDF', $pdf);
            $this->assertSame($f === 'a4' ? 2 : 26, preg_match_all('~/Type /Page\b(?!s)~', $pdf));
        }
        $this->as()->getJson("/api/v1/products/labels?items={$a->id}:5000")->assertStatus(422);
        $this->as('employee')->getJson("/api/v1/products/labels?items={$a->id}:1")->assertForbidden();
        $this->as('employee')->postJson('/api/v1/products/barcodes')->assertForbidden();
    }
}
