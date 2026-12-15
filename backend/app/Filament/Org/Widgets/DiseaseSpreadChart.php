<?php

namespace App\Filament\Org\Widgets;

use Carbon\CarbonImmutable;
use Filament\Widgets\ChartWidget;

/** Plants newly reported per week for each followed condition (data handed in by the reports page). */
class DiseaseSpreadChart extends ChartWidget
{
    protected static bool $isLazy = false;

    protected static bool $isDiscovered = false;

    protected ?string $maxHeight = '280px';

    /** @var array{weeks: list<string>, series: list<array<string, mixed>>} */
    public array $spread = ['weeks' => [], 'series' => []];

    private const COLORS = ['#dc2626', '#2563eb', '#16a34a', '#9333ea', '#ea580c', '#0891b2'];

    public function getHeading(): ?string
    {
        return __('web.health_reports.spread_chart');
    }

    protected function getType(): string
    {
        return 'line';
    }

    /** @return array<string, mixed> */
    protected function getData(): array
    {
        return [
            'labels' => array_map(fn (string $week) => CarbonImmutable::parse($week)->translatedFormat('j M'), $this->spread['weeks']),
            'datasets' => array_map(fn (array $series, int $i) => [
                'label' => $series['name'],
                'data' => $series['plants'],
                'borderColor' => self::COLORS[$i % count(self::COLORS)],
                'backgroundColor' => self::COLORS[$i % count(self::COLORS)],
                'tension' => 0.3,
            ], $this->spread['series'], array_keys($this->spread['series'])),
        ];
    }

    /** @return array<string, mixed> */
    protected function getOptions(): array
    {
        return ['scales' => [
            'x' => ['reverse' => app()->getLocale() === 'ar'],
            'y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0], 'position' => app()->getLocale() === 'ar' ? 'right' : 'left'],
        ]];
    }
}
