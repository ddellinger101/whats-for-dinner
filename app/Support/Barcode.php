<?php

namespace App\Support;

/**
 * Turns whatever a scanner or a thumb produced into one canonical barcode.
 *
 * Scanners report UPC-A (12 digits), UPC-E (8, compressed), EAN-13 (13) and
 * EAN-8 (8). The same can of beans read as UPC-A and as EAN-13 differs only by
 * a leading zero, so everything is stored as a 13-digit EAN: a product scanned
 * once in either form is then found again in the other.
 *
 * The check digit is verified before anything else happens. A misread costs a
 * request to a free public service and, worse, could cache the wrong product
 * under a real barcode.
 */
final class Barcode
{
    /**
     * The canonical 13-digit form, or null for anything that is not a valid
     * barcode.
     *
     * $format only matters for eight digits, which are ambiguous: UPC-E and
     * EAN-8 are both eight long, and only the scanner knows which it read.
     * Typed-in eight-digit codes are taken as EAN-8.
     */
    public static function normalize(?string $raw, ?string $format = null): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $raw) ?? '';

        if (strlen($digits) === 8 && self::isUpcE($format)) {
            $digits = self::expandUpcE($digits) ?? '';
        }

        // GTIN-14 with a zero indicator is the same item as its GTIN-13.
        if (strlen($digits) === 14 && $digits[0] === '0') {
            $digits = substr($digits, 1);
        }

        if (! in_array(strlen($digits), [8, 12, 13], true) || ! self::hasValidCheckDigit($digits)) {
            return null;
        }

        // Left-padding with zeros keeps a GTIN's check digit valid, which is
        // why every GTIN length can share one canonical width.
        return str_pad($digits, 13, '0', STR_PAD_LEFT);
    }

    /**
     * The forms worth asking a database for, best first.
     *
     * Open Food Facts files American products under their 13-digit form but
     * has older entries under the bare UPC, and EAN-8 products under eight
     * digits.
     *
     * @return list<string>
     */
    public static function lookupForms(string $ean13): array
    {
        $forms = [$ean13];

        if (str_starts_with($ean13, '00000')) {
            $forms[] = substr($ean13, 5);
        } elseif (str_starts_with($ean13, '0')) {
            $forms[] = substr($ean13, 1);
        }

        return $forms;
    }

    /**
     * For comparing against databases that store GTINs with or without
     * padding, such as USDA's gtinUpc.
     */
    public static function withoutLeadingZeros(string $code): string
    {
        return ltrim(preg_replace('/\D/', '', $code) ?? '', '0');
    }

    /**
     * The standard GTIN check: weights of 3 and 1 alternate leftwards from the
     * digit before the check digit.
     */
    public static function hasValidCheckDigit(string $digits): bool
    {
        if ($digits === '' || ! ctype_digit($digits)) {
            return false;
        }

        $body = substr($digits, 0, -1);
        $sum = 0;

        foreach (array_reverse(str_split($body)) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === (int) substr($digits, -1);
    }

    /**
     * UPC-E is UPC-A with zeros squeezed out. The last of the six middle
     * digits says where they went.
     */
    public static function expandUpcE(string $upcE): ?string
    {
        if (strlen($upcE) === 6) {
            // Bare six digits: number system 0, check digit worked out below.
            $upcE = '0'.$upcE.'0';
            $computeCheck = true;
        }

        if (strlen($upcE) !== 8 || ! ctype_digit($upcE) || ! in_array($upcE[0], ['0', '1'], true)) {
            return null;
        }

        [$ns, $m, $check] = [$upcE[0], substr($upcE, 1, 6), $upcE[7]];
        $last = (int) $m[5];

        $body = match (true) {
            $last <= 2 => $m[0].$m[1].$m[5].'0000'.$m[2].$m[3].$m[4],
            $last === 3 => $m[0].$m[1].$m[2].'00000'.$m[3].$m[4],
            $last === 4 => $m[0].$m[1].$m[2].$m[3].'00000'.$m[4],
            default => $m[0].$m[1].$m[2].$m[3].$m[4].'0000'.$m[5],
        };

        $upcA = $ns.$body;

        if ($computeCheck ?? false) {
            foreach (range(0, 9) as $digit) {
                if (self::hasValidCheckDigit($upcA.$digit)) {
                    return $upcA.$digit;
                }
            }
        }

        return $upcA.$check;
    }

    private static function isUpcE(?string $format): bool
    {
        return in_array(strtolower(str_replace(['-', ' '], '_', (string) $format)), ['upc_e', 'upce'], true);
    }
}
