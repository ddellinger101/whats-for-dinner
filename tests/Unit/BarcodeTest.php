<?php

namespace Tests\Unit;

use App\Support\Barcode;
use PHPUnit\Framework\TestCase;

class BarcodeTest extends TestCase
{
    public function test_upc_a_gains_a_leading_zero(): void
    {
        $this->assertSame('0737628064502', Barcode::normalize('737628064502'));
    }

    public function test_ean_13_is_kept_as_it_is(): void
    {
        $this->assertSame('4006381333931', Barcode::normalize('4006381333931'));
    }

    public function test_ean_8_is_padded_to_thirteen(): void
    {
        $this->assertSame('0000096385074', Barcode::normalize('96385074'));
    }

    public function test_upc_e_is_expanded_when_the_scanner_says_so(): void
    {
        // The textbook pair: UPC-E 04252614 is UPC-A 042100005264.
        $this->assertSame('0042100005264', Barcode::normalize('04252614', 'upc_e'));
        $this->assertSame('0042100005264', Barcode::normalize('04252614', 'UPC_E'));
    }

    public function test_a_bad_check_digit_is_rejected(): void
    {
        $this->assertNull(Barcode::normalize('737628064503'));
        $this->assertNull(Barcode::normalize('4006381333932'));
    }

    public function test_spaces_and_dashes_are_ignored(): void
    {
        $this->assertSame('0737628064502', Barcode::normalize(' 7 37628-06450 2 '));
        $this->assertSame('4006381333931', Barcode::normalize('400-6381-33393-1'));
    }

    public function test_anything_else_is_rejected(): void
    {
        $this->assertNull(Barcode::normalize(''));
        $this->assertNull(Barcode::normalize(null));
        $this->assertNull(Barcode::normalize('12345'));
        $this->assertNull(Barcode::normalize('abc'));
    }

    public function test_a_zero_led_gtin_14_is_its_gtin_13(): void
    {
        $this->assertSame('0737628064502', Barcode::normalize('00737628064502'));
    }

    public function test_lookup_tries_the_canonical_form_then_the_shorter_one(): void
    {
        $this->assertSame(['0737628064502', '737628064502'], Barcode::lookupForms('0737628064502'));
        $this->assertSame(['0000096385074', '96385074'], Barcode::lookupForms('0000096385074'));
        $this->assertSame(['4006381333931'], Barcode::lookupForms('4006381333931'));
    }

    public function test_comparison_ignores_leading_zeros(): void
    {
        $this->assertSame(Barcode::withoutLeadingZeros('0737628064502'), Barcode::withoutLeadingZeros('737628064502'));
    }
}
