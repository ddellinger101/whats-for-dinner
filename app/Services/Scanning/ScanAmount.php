<?php

namespace App\Services\Scanning;

use App\Models\Product;
use App\Support\UnitConversion;

/**
 * How much a number of scanned packages adds to the pantry, in the pantry's
 * own unit.
 *
 * The pantry might count chicken broth in cups, cans or not at all, and the
 * carton says 32 fl oz. Weight converts to weight and volume to volume —
 * never one into the other, since that needs a density nobody has. When the
 * pantry counts in cans or jars, a package is one of them. When nothing lines
 * up, the amount is left unknown and a note says so, rather than adding a
 * number in the wrong unit to the one already there.
 */
final class ScanAmount
{
    /** Units that mean "one of these packages". */
    private const PACKAGE_UNITS = [
        'can', 'jar', 'package', 'bottle', 'bag', 'box', 'carton', 'tub', 'container',
        'block', 'loaf', 'pack', 'head', 'bunch', 'bulb',
    ];

    /**
     * @return array{quantity: float|null, unit: string|null, note: string|null}
     */
    public static function for(Product $product, float $packages, ?string $target): array
    {
        $packages = max(0.0, $packages);
        $size = $product->package_quantity;
        $sizeUnit = $product->package_unit;
        $target = self::clean($target);

        // Sold by the piece: a dozen eggs is twelve eggs.
        if ($sizeUnit === 'count' && $size !== null && ($target === null || UnitConversion::family($target) === null)
            && ! in_array($target, self::PACKAGE_UNITS, true)) {
            return self::result($size * $packages, $target);
        }

        if ($target !== null && in_array($target, self::PACKAGE_UNITS, true)) {
            return self::result($packages, $target);
        }

        if ($size === null || $sizeUnit === null || $sizeUnit === 'count') {
            if ($target === null) {
                return self::result($packages, 'package');
            }

            return self::unknown($product, $target);
        }

        $total = $size * $packages;

        if ($target === null) {
            return self::result($total, $sizeUnit);
        }

        $converted = UnitConversion::convert($total, $sizeUnit, $target);

        if ($converted !== null) {
            return self::result($converted, $target);
        }

        // An unconvertible unit that is not a container either — "clove",
        // "slice" — still reads naturally as one per package.
        if (UnitConversion::family($target) === null) {
            return self::result($packages, $target);
        }

        return self::unknown($product, $target);
    }

    private static function result(float $quantity, ?string $unit): array
    {
        return ['quantity' => round($quantity, 3), 'unit' => $unit, 'note' => null];
    }

    private static function unknown(Product $product, string $target): array
    {
        $size = $product->packageLabel() ?? 'no size on the label';

        return [
            'quantity' => null,
            'unit' => $target,
            'note' => "Couldn't turn {$size} into {$target}, so the amount is now unknown. Set it on the pantry screen.",
        ];
    }

    private static function clean(?string $unit): ?string
    {
        $unit = trim(mb_strtolower((string) $unit));

        return $unit === '' ? null : $unit;
    }
}
