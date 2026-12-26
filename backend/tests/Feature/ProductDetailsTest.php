<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Specifications per category, the product picture, and the stock list. */
class ProductDetailsTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        \App\Support\AccountMap::flush();
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->employee = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
    }

    private function as(User $u): static
    {
        return $this->actingAs($u, 'api');
    }

    private function product(string $sku, array $extra = []): Product
    {
        return Product::create($extra + ['sku' => $sku, 'name' => "Produit {$sku}", 'cost_price' => 100, 'sale_price' => 150, 'min_stock_level' => 5])->refresh();
    }

    public function test_a_category_says_which_specifications_to_fill_in(): void
    {
        $fields = [['name' => 'Capacité', 'type' => 'number', 'unit' => 'kg'], ['name' => 'Couleur', 'type' => 'choice', 'options' => ['Blanc', 'Gris']]];
        $id = $this->as($this->manager)->postJson('/api/v1/categories', ['name' => 'Machines à laver', 'spec_fields' => $fields, 'default_margin' => 25])
            ->assertCreated()->assertJsonPath('spec_fields.0.unit', 'kg')->assertJsonPath('default_margin', 25)->json('id');
        $this->as($this->manager)->patchJson("/api/v1/categories/{$id}", ['spec_fields' => [['name' => 'X', 'type' => 'other']]])->assertStatus(422);

        $this->as($this->manager)->postJson('/api/v1/products', ['sku' => 'ML-8', 'name' => 'Lavante', 'category' => $id, 'specs' => ['Capacité' => 8, 'Couleur' => 'Blanc', 'Marque' => ' '], 'extra_cost' => 12.5])
            ->assertCreated()->assertJsonPath('specs.Capacité', '8')->assertJsonMissingPath('specs.Marque')->assertJsonPath('extra_cost', '12.500');
    }

    public function test_empty_optional_boxes_are_accepted(): void
    {
        $id = $this->as($this->manager)->postJson('/api/v1/products', ['sku' => 'V', 'name' => 'Vide', 'description' => '', 'unit' => ''])
            ->assertCreated()->assertJsonPath('description', '')->json('id');
        $this->as($this->manager)->postJson('/api/v1/stock/movements', ['product' => $id, 'movement_type' => 'in', 'quantity' => 2, 'reason' => ''])->assertCreated();
    }

    public function test_products_are_filtered_by_specification_stock_and_warehouse(): void
    {
        $white = $this->product('A', ['specs' => ['Couleur' => 'Blanc', "L'usage" => 'été']]);
        $grey = $this->product('B', ['specs' => ['Couleur' => 'Gris']]);
        $none = $this->product('C');
        StockService::recordMovement($white->id, 'in', 20, $this->manager);
        StockService::recordMovement($grey->id, 'in', 3, $this->manager);

        $get = fn (string $q) => $this->as($this->employee)->getJson("/api/v1/products?{$q}")->assertOk();
        $this->assertSame([$white->id], array_column($get('spec[Couleur]=Blanc')->json('results'), 'id'));
        $this->assertSame([$white->id], array_column($get('spec['.rawurlencode("L'usage").']='.rawurlencode('été'))->json('results'), 'id'));
        $this->assertSame([], $get('spec[Couleur]='.rawurlencode("' OR 1=1 --"))->json('results'));
        $this->assertSame([$white->id], array_column($get('stock=ok')->json('results'), 'id'));
        $this->assertSame([$grey->id], array_column($get('stock=low')->json('results'), 'id'));
        $this->assertSame([$none->id], array_column($get('stock=out')->json('results'), 'id'));

        $r = $get('with_stock=1');
        $r->assertJsonPath('totals.pieces', 23)->assertJsonPath('totals.low', 2);
        $this->assertEquals(20, (float) $r->json('results.0.warehouses.0.quantity'));
        $warehouse = $r->json('results.0.warehouses.0.id');
        $this->assertCount(2, $get("warehouse={$warehouse}")->json('results'));
    }

    /** The smallest useful JPEG file, so the test needs no image library. */
    private function jpeg(int $w = 40, int $h = 30): UploadedFile
    {
        $bytes = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xC0\x00\x0B\x08".pack('nn', $h, $w)."\x01\x01\x11\x00\xFF\xD9";

        return UploadedFile::fake()->createWithContent('p.jpg', $bytes);
    }

    public function test_a_picture_is_stored_served_replaced_and_removed(): void
    {
        Storage::fake('local');
        $p = $this->product('A');
        $url = "/api/v1/products/{$p->id}/image";
        $this->as($this->employee)->getJson($url)->assertNotFound();
        $this->as($this->employee)->postJson($url, ['file' => $this->jpeg(), 'thumb' => $this->jpeg()])->assertForbidden();

        $first = $this->as($this->manager)->postJson($url, ['file' => $this->jpeg(1400, 900), 'thumb' => $this->jpeg()])->assertOk()->json('image');
        $path = $p->refresh()->image_path;
        $this->as($this->employee)->get("{$url}?size=small")->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $this->as($this->manager)->postJson($url, ['file' => $this->jpeg(), 'thumb' => $this->jpeg()])->assertOk();
        $this->assertNotSame($first, $p->refresh()->toApi()['image']);
        Storage::disk('local')->assertMissing($path);

        // A script renamed to .jpg is not a picture, and a huge one is refused.
        $this->as($this->manager)->postJson($url, ['file' => UploadedFile::fake()->createWithContent('x.jpg', '<?php echo 1;'), 'thumb' => $this->jpeg()])->assertStatus(422);
        $this->as($this->manager)->postJson($url, ['file' => $this->jpeg(9000, 9000), 'thumb' => $this->jpeg()])->assertStatus(422);
        $this->as($this->manager)->deleteJson($url)->assertOk()->assertJsonPath('image', null);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
