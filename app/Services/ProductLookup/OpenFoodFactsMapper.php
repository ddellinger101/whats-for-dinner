<?php

namespace App\Services\ProductLookup;

use App\Models\Product;
use App\Support\PackageSize;

/**
 * An Open Food Facts v2 product response, as Product attributes.
 *
 * https://openfoodfacts.github.io/openfoodfacts-server/api/
 */
final class OpenFoodFactsMapper
{
    /** Open Food Facts nutriment keys for the nutrients kept. */
    private const NUTRIENTS = [
        'kcal' => 'energy-kcal',
        'protein' => 'proteins',
        'carbs' => 'carbohydrates',
        'fat' => 'fat',
        'fiber' => 'fiber',
        'sugar' => 'sugars',
        'sodium' => 'sodium',
    ];

    /**
     * Null when the response says the product is not there. That is read
     * from status in the body, not the HTTP code: a miss can come back 200.
     *
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>|null
     */
    public function map(array $response): ?array
    {
        if ((int) ($response['status'] ?? 0) !== 1 || ! is_array($response['product'] ?? null)) {
            return null;
        }

        $p = $response['product'];

        // The structured fields first; the free-text "quantity" only when
        // they are missing, since it holds things like "16 oz (454g)".
        $package = PackageSize::make($p['product_quantity'] ?? null, $p['product_quantity_unit'] ?? null)
            ?? PackageSize::parse($p['quantity'] ?? null);

        $servingQuantity = is_numeric($p['serving_quantity'] ?? null) ? (float) $p['serving_quantity'] : null;
        $servingUnit = PackageSize::unit($p['serving_quantity_unit'] ?? null)
            ?? ($servingQuantity !== null ? $this->guessServingUnit($package) : null);

        $nutriments = is_array($p['nutriments'] ?? null) ? $p['nutriments'] : [];
        $per100 = [];
        $perServing = [];

        foreach (self::NUTRIENTS as $key => $field) {
            $per100[$key] = $this->number($nutriments[$field.'_100g'] ?? null);
            $perServing[$key] = $this->number($nutriments[$field.'_serving'] ?? null);
        }

        // Open Food Facts gives sodium in grams; a label says milligrams.
        foreach (['per100', 'perServing'] as $set) {
            if (${$set}['sodium'] !== null) {
                ${$set}['sodium'] = round(${$set}['sodium'] * 1000, 1);
            }
        }

        $name = trim((string) ($p['product_name'] ?? '')) ?: trim((string) ($p['product_name_en'] ?? '')) ?: trim((string) ($p['generic_name'] ?? ''));

        return [
            'name' => $name !== '' ? $name : 'Unnamed product',
            'brand' => $this->firstBrand($p['brands'] ?? null),
            'image_url' => ($p['image_front_small_url'] ?? null) ?: null,
            'package_quantity' => $package[0] ?? null,
            'package_unit' => $package[1] ?? null,
            'serving_size_text' => ($p['serving_size'] ?? null) ?: null,
            'serving_quantity' => $servingQuantity,
            'serving_unit' => $servingUnit,
            'nutrition' => Product::nutritionFrom($per100, $perServing, $servingQuantity),
            'source' => Product::SOURCE_OPEN_FOOD_FACTS,
            'source_id' => (string) ($response['code'] ?? $p['code'] ?? ''),
        ];
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /** "Simply Asia, Thai Kitchen" is one product with a parent brand. */
    private function firstBrand(mixed $brands): ?string
    {
        $first = trim(explode(',', (string) $brands)[0]);

        return $first === '' ? null : $first;
    }

    /** Drinks are served by volume, everything else by weight. */
    private function guessServingUnit(?array $package): string
    {
        return in_array($package[1] ?? null, ['ml', 'l', 'fl oz', 'cup'], true) ? 'ml' : 'g';
    }
}
