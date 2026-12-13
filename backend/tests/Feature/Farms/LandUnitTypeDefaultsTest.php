<?php

namespace Tests\Feature\Farms;

use App\Domains\Farms\Enums\LandUnitType;
use App\Http\Presenters\MapPresenter;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** A new area drawn inside another one is suggested the next level down. */
class LandUnitTypeDefaultsTest extends TestCase
{
    #[Test]
    public function new_areas_follow_the_parent_level(): void
    {
        $this->assertSame(LandUnitType::Field, LandUnitType::defaultFor(null));
        $this->assertSame(LandUnitType::Block, LandUnitType::defaultFor(LandUnitType::Field));
        $this->assertSame(LandUnitType::Section, LandUnitType::defaultFor(LandUnitType::Block));
        $this->assertSame(LandUnitType::Bed, LandUnitType::defaultFor(LandUnitType::Section));
        $this->assertSame(LandUnitType::Bed, LandUnitType::defaultFor(LandUnitType::Greenhouse));
        $this->assertSame(LandUnitType::Field, LandUnitType::defaultFor(LandUnitType::Pond));
    }

    #[Test]
    public function the_map_page_sends_the_suggestion_for_each_type(): void
    {
        $types = collect(app(MapPresenter::class)->options()['land_unit_types'])->keyBy('value');

        $this->assertSame('block', $types['field']['child_default']);
        $this->assertSame('section', $types['block']['child_default']);
    }
}
