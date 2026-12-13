<?php

namespace App\Services\Scanning;

use App\Models\InventoryFlag;
use App\Models\Product;

/**
 * A product as the scan screens need it: what it is, what it counts toward,
 * what is in the pantry now, and — when it is not linked yet — what it
 * probably is.
 */
class ProductPresenter
{
    public function __construct(
        private readonly ProductMatcher $matcher = new ProductMatcher,
    ) {}

    /** @return array<string, mixed> */
    public function present(Product $product): array
    {
        $product->loadMissing('ingredient');
        $flag = $product->ingredient_id
            ? InventoryFlag::where('ingredient_id', $product->ingredient_id)->first()
            : null;

        return [
            'barcode' => $product->barcode,
            'name' => $product->name,
            'brand' => $product->brand,
            'image_url' => $product->image_url,
            'package_quantity' => $product->package_quantity,
            'package_unit' => $product->package_unit,
            'package_label' => $product->packageLabel(),
            'serving_size_text' => $product->serving_size_text,
            'serving_quantity' => $product->serving_quantity,
            'serving_unit' => $product->serving_unit,
            'per_serving' => collect(Product::NUTRIENTS)
                ->mapWithKeys(fn ($n) => [$n => $product->perServing($n)])
                ->all(),
            'source' => $product->source,
            'ingredient' => $product->ingredient
                ? ['id' => $product->ingredient->id, 'name' => $product->ingredient->name]
                : null,
            'pantry' => $flag ? [
                'in_stock' => $flag->has_stock,
                'quantity' => $flag->quantity === null ? null : (float) $flag->quantity,
                'unit' => $flag->unit,
                'label' => $flag->has_stock ? $flag->amountLabel() : 'Out',
                // What "used one package" would take away, in the pantry's unit.
                'per_package' => ScanAmount::for($product, 1, $flag->unit)['quantity'],
            ] : null,
            'suggestions' => $product->ingredient_id ? [] : $this->matcher->suggest($product),
        ];
    }
}
