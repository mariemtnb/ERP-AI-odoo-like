<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The optional picture of a product: a large view and a thumbnail.
 * The browser redraws both as JPEG before sending them (which also removes the
 * place and camera details of a phone photo), so the server needs no image library.
 */
class ProductImageService
{
    public static function store(Product $product, UploadedFile $file, UploadedFile $thumb): Product
    {
        $path = "product-images/{$product->id}-".Str::random(12).'.jpg';
        Storage::disk('local')->put($path, $file->getContent());
        Storage::disk('local')->put(self::thumb($path), $thumb->getContent());

        return self::swap($product, $path);
    }

    public static function remove(Product $product): Product
    {
        return self::swap($product, null);
    }

    public static function thumb(string $path): string
    {
        return Str::replaceLast('.jpg', '-s.jpg', $path);
    }

    private static function swap(Product $product, ?string $path): Product
    {
        $old = $product->image_path;
        $product->update(['image_path' => $path]);
        if ($old) {
            Storage::disk('local')->delete([$old, self::thumb($old)]);
        }

        return $product;
    }
}
