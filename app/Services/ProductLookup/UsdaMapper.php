<?php

namespace App\Services\ProductLookup;

use App\Models\Product;
use App\Support\Barcode;
use App\Support\PackageSize;
use Illuminate\Support\Str;

/**
 * A USDA FoodData Central branded-food search response, as Product attributes.
 *
 * The search is full text, so a barcode query can return near misses; only a
 * result whose GTIN matches is accepted.
 */
final class UsdaMapper
{
    /** FDC nutrient numbers. Branded values are per 100 g or ml. */
    private const NUTRIENTS = [
        'kcal' => '208',
        'protein' => '203',
        'carbs' => '205',
        'fat' => '204',
        'fiber' => '291',
        'sugar' => '269',
        'sodium' => '307',
    ];

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>|null
     */
    public function map(array $response, string $barcode): ?array
    {
        $wanted = Barcode::withoutLeadingZeros($barcode);

        $food = collect($response['foods'] ?? [])
            ->first(fn ($food) => is_array($food) && Barcode::withoutLeadingZeros((string) ($food['gtinUpc'] ?? '')) === $wanted);

        if (! $food) {
            return null;
        }

        $per100 = array_fill_keys(array_keys(self::NUTRIENTS), null);

        foreach ($food['foodNutrients'] ?? [] as $nutrient) {
            $key = array_search((string) ($nutrient['nutrientNumber'] ?? ''), self::NUTRIENTS, true);

            if ($key === false || ! is_numeric($nutrient['value'] ?? null)) {
                continue;
            }

            $value = (float) $nutrient['value'];

            // Sodium is kept in mg; everything else in grams.
            if ($key !== 'sodium' && strtoupper((string) ($nutrient['unitName'] ?? 'G')) === 'MG') {
                $value /= 1000;
            }

            $per100[$key] = $value;
        }

        $servingQuantity = is_numeric($food['servingSize'] ?? null) ? (float) $food['servingSize'] : null;
        $servingUnit = match (strtoupper((string) ($food['servingSizeUnit'] ?? ''))) {
            'GRM', 'G' => 'g',
            'MLT', 'ML' => 'ml',
            default => null,
        };

        $household = trim((string) ($food['householdServingFullText'] ?? ''));
        $servingText = $household !== '' && $servingQuantity !== null && $servingUnit !== null
            ? $household.' ('.Product::formatAmount($servingQuantity).' '.$servingUnit.')'
            : ($household ?: null);

        // "5.5 oz/155 g": the first figure is the one on the front of the box.
        $package = PackageSize::parse(explode('/', (string) ($food['packageWeight'] ?? ''))[0])
            ?? PackageSize::parse($food['packageWeight'] ?? null);

        return [
            'name' => $this->tidy((string) ($food['description'] ?? '')) ?: 'Unnamed product',
            'brand' => $this->tidy((string) ($food['brandName'] ?? $food['brandOwner'] ?? '')) ?: null,
            'image_url' => null,
            'package_quantity' => $package[0] ?? null,
            'package_unit' => $package[1] ?? null,
            'serving_size_text' => $servingText,
            'serving_quantity' => $servingUnit !== null ? $servingQuantity : null,
            'serving_unit' => $servingUnit,
            // Per-100 values are only meaningful per gram or millilitre.
            'nutrition' => Product::nutritionFrom($per100, [], $servingUnit !== null ? $servingQuantity : null),
            'source' => Product::SOURCE_USDA,
            'source_id' => (string) ($food['fdcId'] ?? ''),
        ];
    }

    /** USDA writes everything in capitals. */
    private function tidy(string $text): string
    {
        $text = trim($text);

        return $text === mb_strtoupper($text) ? Str::title(mb_strtolower($text)) : $text;
    }
}
