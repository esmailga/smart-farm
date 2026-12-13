<?php

namespace Tests\Feature\Reference;

use App\Domains\Reference\Exceptions\UnitConversionException;
use App\Domains\Reference\Models\Unit;
use App\Domains\Reference\Services\UnitConverter;
use App\Domains\Tenancy\Models\Organization;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UnitConverterTest extends TestCase
{
    private UnitConverter $converter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->converter = app(UnitConverter::class);
    }

    #[Test]
    public function converts_to_the_canonical_unit(): void
    {
        $quantity = $this->converter->toBase('2.5', 't');

        $this->assertSame('2.5', $quantity->value);
        $this->assertSame('t', $quantity->unitCode);
        $this->assertSame('2500', $quantity->baseValue);
        $this->assertSame('kg', $quantity->baseUnitCode);
        $this->assertSame('m2', $this->converter->toBase(1, 'ha')->baseUnitCode);
    }

    #[Test]
    public function converts_between_units_of_the_same_dimension(): void
    {
        $this->assertSame('1500', $this->converter->convert('1.5', 'kg', 'g'));
        $this->assertSame('2.5', $this->converter->convert(25000, 'm2', 'ha'));
        $this->assertSame('10', $this->converter->convert(10000, 'm2', 'dunam'));
        $this->assertSame('100', $this->converter->convert(212, 'f', 'c'));
        $this->assertSame('0', $this->converter->convert(32, 'f', 'c'));
    }

    #[Test]
    public function refuses_to_mix_dimensions(): void
    {
        $this->expectException(UnitConversionException::class);
        $this->converter->convert(1, 'kg', 'l');
    }

    #[Test]
    public function rejects_unknown_units(): void
    {
        $this->expectException(UnitConversionException::class);
        $this->converter->toBase(1, 'not-a-unit');
    }

    #[Test]
    public function organizations_can_define_their_own_units(): void
    {
        $organization = Organization::factory()->create();
        Unit::query()->create([
            'organization_id' => $organization->id,
            'code' => 'crate',
            'dimension' => 'mass',
            'name_translations' => ['ar' => 'صندوق', 'en' => 'Crate'],
            'symbol_translations' => ['ar' => 'صندوق', 'en' => 'crate'],
            'to_base_factor' => '18',
            'to_base_offset' => '0',
        ]);

        $this->assertSame('36', $this->converter->toBase(2, 'crate', $organization->id)->baseValue);

        $this->expectException(UnitConversionException::class);
        $this->converter->toBase(2, 'crate'); // not visible to others
    }

    #[Test]
    public function unit_names_are_translated(): void
    {
        $unit = Unit::query()->where('code', 'kg')->firstOrFail();

        app()->setLocale('ar');
        $this->assertSame('كيلوغرام', $unit->name);
        app()->setLocale('en');
        $this->assertSame('Kilogram', $unit->name);
    }
}
