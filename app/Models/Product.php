<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One scanned product, cached under its barcode.
 *
 * Filled from Open Food Facts or USDA the first time a barcode is seen, or by
 * hand when neither knows it, and never fetched again after that. The link to
 * an ingredient is the household's own answer to "what is this, for cooking
 * purposes?", asked once per barcode.
 */
class Product extends Model
{
    public const SOURCE_OPEN_FOOD_FACTS = 'openfoodfacts';

    public const SOURCE_USDA = 'usda';

    public const SOURCE_MANUAL = 'manual';

    /** Nutrients kept, in the order they are shown. Grams, sodium in mg. */
    public const NUTRIENTS = ['kcal', 'protein', 'carbs', 'fat', 'fiber', 'sugar', 'sodium'];

    protected $primaryKey = 'barcode';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'barcode', 'name', 'brand', 'image_url',
        'package_quantity', 'package_unit',
        'serving_size_text', 'serving_quantity', 'serving_unit',
        'nutrition', 'source', 'source_id', 'fetched_at', 'ingredient_id',
    ];

    protected function casts(): array
    {
        return [
            'package_quantity' => 'float',
            'serving_quantity' => 'float',
            'nutrition' => 'array',
            'fetched_at' => 'datetime',
        ];
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function packageLabel(): ?string
    {
        if ($this->package_quantity === null) {
            return null;
        }

        return self::formatAmount($this->package_quantity).' '.($this->package_unit === 'count' ? 'ct' : $this->package_unit);
    }

    /** A nutrient per serving, falling back to per 100 when there is no serving. */
    public function perServing(string $nutrient): ?float
    {
        $value = $this->nutrition['per_serving'][$nutrient] ?? null;

        return $value === null ? null : (float) $value;
    }

    public function per100(string $nutrient): ?float
    {
        $value = $this->nutrition['per_100'][$nutrient] ?? null;

        return $value === null ? null : (float) $value;
    }

    /**
     * Per-serving figures worked out from per-100 ones, which is all most
     * Open Food Facts entries carry.
     *
     * @param  array<string, float|null>  $per100
     * @param  array<string, float|null>  $perServing
     * @return array{per_100: array<string, float|null>, per_serving: array<string, float|null>}|null
     */
    public static function nutritionFrom(array $per100, array $perServing, ?float $servingQuantity): ?array
    {
        $out = ['per_100' => [], 'per_serving' => []];

        foreach (self::NUTRIENTS as $key) {
            $hundred = isset($per100[$key]) && is_numeric($per100[$key]) ? round((float) $per100[$key], 2) : null;
            $serving = isset($perServing[$key]) && is_numeric($perServing[$key]) ? round((float) $perServing[$key], 2) : null;

            if ($serving === null && $hundred !== null && $servingQuantity) {
                $serving = round($hundred * $servingQuantity / 100, 2);
            }

            if ($hundred === null && $serving !== null && $servingQuantity) {
                $hundred = round($serving * 100 / $servingQuantity, 2);
            }

            $out['per_100'][$key] = $hundred;
            $out['per_serving'][$key] = $serving;
        }

        $any = array_filter([...$out['per_100'], ...$out['per_serving']], fn ($v) => $v !== null);

        return $any === [] ? null : $out;
    }

    public static function formatAmount(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
