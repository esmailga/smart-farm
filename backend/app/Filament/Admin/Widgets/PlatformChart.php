<?php

namespace App\Filament\Admin\Widgets;

use Carbon\CarbonImmutable;
use Filament\Widgets\ChartWidget;

/** Bars of one colour with the platform's figures; the panel's first page shows several. */
abstract class PlatformChart extends ChartWidget
{
    protected static bool $isLazy = false;

    protected static bool $isDiscovered = false;

    protected ?string $pollingInterval = null;

    protected ?string $maxHeight = '260px';

    /** Names written beside their bars instead of months below them. */
    protected bool $sideways = false;

    /** @return array<string, float|int> label => value, in the order shown */
    abstract protected function values(): array;

    abstract protected function unit(): string;

    protected function getType(): string
    {
        return 'bar';
    }

    /** @return array<string, mixed> */
    protected function getData(): array
    {
        $values = $this->values();

        return ['labels' => array_map(strval(...), array_keys($values)), 'datasets' => [[
            'label' => $this->unit(), 'data' => array_values($values), 'maxBarThickness' => 28, 'borderRadius' => 4, 'borderWidth' => 0,
            'backgroundColor' => $this->hex(), 'hoverBackgroundColor' => $this->hex(),
        ]]];
    }

    abstract protected function hex(): string;

    /** @return array<string, mixed> */
    protected function getOptions(): array
    {
        $arabic = app()->getLocale() === 'ar';
        $numbers = ['beginAtZero' => true, 'suggestedMax' => 4, 'ticks' => ['precision' => 0]];
        $names = ['grid' => ['display' => false], 'ticks' => ['autoSkip' => ! $this->sideways, 'maxRotation' => 0]];

        return [
            'indexAxis' => $this->sideways ? 'y' : 'x',
            // One series: the heading names it.
            'plugins' => ['legend' => ['display' => false]],
            'scales' => $this->sideways
                ? ['x' => [...$numbers, 'reverse' => $arabic], 'y' => [...$names, 'position' => $arabic ? 'right' : 'left']]
                : ['x' => [...$names, 'reverse' => $arabic], 'y' => [...$numbers, 'position' => $arabic ? 'right' : 'left']],
        ];
    }

    /**
     * @param  array<string, float>  $months  "2026-12" => value
     * @return array<string, float>
     */
    protected static function named(array $months): array
    {
        $named = [];
        foreach ($months as $month => $value) {
            $named[CarbonImmutable::parse($month.'-01')->translatedFormat('M Y')] = $value;
        }

        return $named;
    }
}
