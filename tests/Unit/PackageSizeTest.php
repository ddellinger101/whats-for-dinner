<?php

namespace Tests\Unit;

use App\Support\PackageSize;
use PHPUnit\Framework\TestCase;

class PackageSizeTest extends TestCase
{
    public function test_plain_sizes(): void
    {
        $this->assertSame([16.0, 'oz'], PackageSize::parse('16 oz'));
        $this->assertSame([500.0, 'g'], PackageSize::parse('500g'));
        $this->assertSame([1.5, 'l'], PackageSize::parse('1,5 L'));
        $this->assertSame([12.0, 'count'], PackageSize::parse('12 ct'));
    }

    public function test_the_first_size_named_wins(): void
    {
        $this->assertSame([16.0, 'oz'], PackageSize::parse('16 oz (454g)'));
        $this->assertSame([5.5, 'oz'], PackageSize::parse('5.5 oz/155 g'));
    }

    public function test_fluid_ounces_are_not_read_as_ounces(): void
    {
        $this->assertSame([12.0, 'fl oz'], PackageSize::parse('12 fl oz'));
        $this->assertSame([64.0, 'fl oz'], PackageSize::parse('64 FL OZ (1.89 L)'));
    }

    public function test_multipacks_multiply_out(): void
    {
        $this->assertSame([300.0, 'g'], PackageSize::parse('2 x 150 g'));
        $this->assertSame([72.0, 'fl oz'], PackageSize::parse('6 × 12 fl oz'));
    }

    public function test_awkward_metric_units_are_scaled(): void
    {
        $this->assertSame([330.0, 'ml'], PackageSize::parse('33 cl'));
        $this->assertSame([330.0, 'ml'], PackageSize::make(33, 'cl'));
    }

    public function test_nothing_readable_is_null(): void
    {
        $this->assertNull(PackageSize::parse(''));
        $this->assertNull(PackageSize::parse('family size'));
        $this->assertNull(PackageSize::make(0, 'g'));
        $this->assertNull(PackageSize::make(5, 'furlongs'));
    }
}
