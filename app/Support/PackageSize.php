<?php

namespace App\Support;

/**
 * Reads package sizes such as "16 oz (454g)", "2 x 150 g" or "5.5 oz/155 g".
 *
 * Product databases describe a package in free text, and the pantry needs a
 * number and a unit it can add up. Units come out in the same spellings the
 * recipe parser uses (g, oz, lb, ml, l, fl oz, cup), plus "count" for things
 * sold by the piece, so UnitConversion can work with them directly.
 */
final class PackageSize
{
    /** Spellings seen on labels => the unit the rest of the app uses. */
    private const UNITS = [
        'g' => 'g', 'gr' => 'g', 'gram' => 'g', 'grams' => 'g', 'grm' => 'g',
        'kg' => 'kg', 'kilogram' => 'kg', 'kilograms' => 'kg',
        'mg' => 'mg',
        'oz' => 'oz', 'ounce' => 'oz', 'ounces' => 'oz', 'onz' => 'oz', 'oz.' => 'oz', 'wt oz' => 'oz', 'net wt oz' => 'oz',
        'lb' => 'lb', 'lbs' => 'lb', 'pound' => 'lb', 'pounds' => 'lb',
        'ml' => 'ml', 'mlt' => 'ml', 'millilitre' => 'ml', 'milliliter' => 'ml', 'millilitres' => 'ml', 'milliliters' => 'ml',
        'cl' => 'cl', 'dl' => 'dl',
        'l' => 'l', 'ltr' => 'l', 'litre' => 'l', 'liter' => 'l', 'litres' => 'l', 'liters' => 'l',
        'fl oz' => 'fl oz', 'floz' => 'fl oz', 'fl. oz' => 'fl oz', 'fl.oz' => 'fl oz', 'fluid ounce' => 'fl oz', 'fluid ounces' => 'fl oz', 'fz' => 'fl oz',
        'cup' => 'cup', 'cups' => 'cup',
        'ct' => 'count', 'count' => 'count', 'pcs' => 'count', 'pc' => 'count', 'pieces' => 'count', 'piece' => 'count',
        'each' => 'count', 'ea' => 'count', 'units' => 'count', 'unit' => 'count', 'eggs' => 'count',
    ];

    /**
     * The canonical spelling for a label's unit, or null if it is not one the
     * pantry can count in.
     */
    public static function unit(?string $unit): ?string
    {
        $unit = trim(preg_replace('/\s+/', ' ', mb_strtolower((string) $unit)) ?? '');
        $unit = rtrim($unit, '.');

        return self::UNITS[$unit] ?? null;
    }

    /**
     * A number and unit in one of the units the pantry can work with, scaling
     * the awkward metric ones (mg, cl, dl) into their everyday neighbours.
     *
     * @return array{0: float, 1: string}|null
     */
    public static function make(float|int|string|null $quantity, ?string $unit): ?array
    {
        if ($quantity === null || $quantity === '' || ! is_numeric($quantity) || (float) $quantity <= 0) {
            return null;
        }

        $unit = self::unit($unit);
        $quantity = (float) $quantity;

        return match ($unit) {
            null => null,
            'mg' => [round($quantity / 1000, 3), 'g'],
            'cl' => [round($quantity * 10, 3), 'ml'],
            'dl' => [round($quantity * 100, 3), 'ml'],
            default => [round($quantity, 3), $unit],
        };
    }

    /**
     * Read free text. The first size named wins — "16 oz (454g)" is 16 oz —
     * and "N x size" multiplies out, so a four-pack of 150 g pots is 600 g.
     *
     * @return array{0: float, 1: string}|null
     */
    public static function parse(?string $text): ?array
    {
        $text = mb_strtolower(trim((string) $text));

        if ($text === '') {
            return null;
        }

        $text = str_replace(',', '.', $text);
        $unitPattern = self::unitPattern();

        // "2 x 150 g", "6 × 12 fl oz"
        if (preg_match('/(\d+(?:\.\d+)?)\s*[x×]\s*(\d+(?:\.\d+)?)\s*('.$unitPattern.')\b/u', $text, $m)) {
            $size = self::make((float) $m[1] * (float) $m[2], $m[3]);
            if ($size) {
                return $size;
            }
        }

        // "16 oz", "1.5l", "12 ct", "1/4 cup"
        if (preg_match('/(\d+\s*\/\s*\d+|\d+(?:\.\d+)?)\s*('.$unitPattern.')(?![a-z])/u', $text, $m)) {
            return self::make(self::number($m[1]), $m[2]);
        }

        return null;
    }

    private static function number(string $text): float
    {
        if (str_contains($text, '/')) {
            [$top, $bottom] = array_map('floatval', explode('/', str_replace(' ', '', $text)));

            return $bottom > 0 ? $top / $bottom : 0.0;
        }

        return (float) $text;
    }

    /** Longest spellings first, so "fl oz" is not read as "oz". */
    private static function unitPattern(): string
    {
        $spellings = array_keys(self::UNITS);
        usort($spellings, fn ($a, $b) => strlen($b) <=> strlen($a));

        return implode('|', array_map(fn ($s) => preg_quote($s, '/'), $spellings));
    }
}
