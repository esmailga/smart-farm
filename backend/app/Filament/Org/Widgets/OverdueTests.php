<?php

namespace App\Filament\Org\Widgets;

use App\Domains\Analysis\Services\OverdueTests as Service;
use App\Filament\Concerns\CalendarSchema;
use App\Filament\Org\Resources\LabTestResource;
use Filament\Widgets\Widget;

/** Above the tests list: requested samples that are late and places due for a new test. */
class OverdueTests extends Widget
{
    protected static bool $isLazy = false;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.overdue-tests';

    /** @return list<array<string, mixed>> */
    public static function rows(): array
    {
        return app(Service::class)->on(array_keys(LabTestResource::farms('viewFarm')));
    }

    protected function getViewData(): array
    {
        return ['rows' => static::rows(), 'crops' => CalendarSchema::crops()];
    }
}
