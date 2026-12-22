<?php

namespace App\Filament\Org\Widgets;

use App\Domains\Analysis\Enums\Measurement;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Services\LabTests;
use App\Support\Filament\AreaColors;
use Carbon\CarbonImmutable;
use Filament\Widgets\ChartWidget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;

/** One measurement over time, from tests of the same place, depth and method as the test on the page. */
class TestHistoryChart extends ChartWidget
{
    protected static bool $isLazy = false;

    protected static bool $isDiscovered = false;

    protected ?string $maxHeight = '280px';

    protected int|string|array $columnSpan = 'full';

    #[Locked]
    public ?Model $record = null;

    public function mount(): void
    {
        $this->filter = array_key_first($this->getFilters() ?? []);
        parent::mount();
    }

    /** @param  LabTest  $test */
    public static function hasHistory(Model $test): bool
    {
        return app(LabTests::class)->history($test) !== [];
    }

    public function getHeading(): ?string
    {
        return __('sections.test_history');
    }

    public function getDescription(): ?string
    {
        return __('fields.test_history_help');
    }

    protected function getType(): string
    {
        return 'line';
    }

    /** @return array<string, string> measurements with at least two numbers */
    protected function getFilters(): ?array
    {
        return array_map(fn (array $series) => $series['measurement']->getLabel(), $this->history());
    }

    /** @return array<string, mixed> */
    protected function getData(): array
    {
        $history = $this->history();
        $series = $history[$this->filter] ?? reset($history);
        if ($series === false) {
            return ['labels' => [], 'datasets' => []];
        }
        /** @var LabTest $test */
        $test = $this->record;
        /** @var Measurement $measurement */
        $measurement = $series['measurement'];
        $line = fn (string $label, ?float $value, string $color) => $value === null ? [] : [[
            'label' => $label, 'data' => array_fill(0, count($series['points']), $value), 'borderColor' => $color, 'backgroundColor' => $color,
            'borderDash' => [6, 4], 'borderWidth' => 1.5, 'pointRadius' => 0,
        ]];

        return [
            'labels' => array_map(fn (array $p) => CarbonImmutable::parse($p['date'])->translatedFormat('j M Y'), $series['points']),
            'datasets' => [
                ['label' => trim($measurement->getLabel().' '.$measurement->unit($test->kind)), 'data' => array_column($series['points'], 'value'),
                    'borderColor' => AreaColors::COLORS['soil'], 'backgroundColor' => AreaColors::COLORS['soil'], 'pointRadius' => 4],
                ...$line(__('fields.low_below'), $series['low_below'], '#f59e0b'),
                ...$line(__('fields.high_above'), $series['high_above'], '#dc2626'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    protected function getOptions(): array
    {
        $arabic = app()->getLocale() === 'ar';

        return ['scales' => ['x' => ['reverse' => $arabic, 'ticks' => ['maxRotation' => 0]], 'y' => ['beginAtZero' => true, 'position' => $arabic ? 'right' : 'left']]];
    }

    /** @return array<string, array{measurement: Measurement, low_below: float|null, high_above: float|null, points: list<array{date: string, value: float}>}> */
    private function history(): array
    {
        return $this->record instanceof LabTest && Gate::allows('view', $this->record) ? once(fn () => app(LabTests::class)->history($this->record)) : [];
    }
}
