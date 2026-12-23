<?php

namespace App\Support\Filament;

use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\HtmlString;
use ReflectionClass;

/**
 * One colour per area of the farm's work (health, water, stock, money…), the same in every
 * panel and in the web app, which is sent this list. It colours the menu icons, the open
 * page's heading and its links. Buttons and status labels keep their own fixed colours.
 */
final class AreaColors
{
    public const COLORS = [
        'farms' => '#15803d',
        'tasks' => '#4338ca',
        'health' => '#be123c',
        'harvest' => '#b45309',
        'fertilizer' => '#4d7c0f',
        'water' => '#0369a1',
        'soil' => '#92400e',
        'stock' => '#6d28d9',
        'equipment' => '#c2410c',
        'money' => '#0f766e',
        'analytics' => '#1d4ed8',
        'crops' => '#3f6212',
        'people' => '#a21caf',
        'system' => '#475569',
    ];

    /** Menu groups, for pages without an entry of their own below. */
    private const GROUPS = [
        'farms' => 'farms', 'operations' => 'tasks', 'health' => 'health', 'inventory' => 'stock',
        'equipment' => 'equipment', 'billing' => 'money', 'money' => 'money', 'catalogue' => 'crops',
        'organization' => 'people', 'customers' => 'people', 'professionals' => 'people', 'system' => 'system',
    ];

    /** Pages whose area differs from their menu group, by address. */
    private const PAGES = [
        'irrigation-plans' => 'water', 'irrigation-blueprints' => 'water',
        'fertilization-plans' => 'fertilizer', 'fertilization-blueprints' => 'fertilizer',
        'lab-tests' => 'soil', 'measurement-ranges' => 'soil', 'test-intervals' => 'soil',
        'harvest-grades' => 'harvest', 'activities' => 'system', 'unit-overrides' => 'system', 'units' => 'system',
        'blueprint-updates' => 'crops', 'prescriptions' => 'health', 'health-reports' => 'health', 'symptom-checker' => 'health',
        'billing' => 'money', 'billing-settings' => 'money',
    ];

    public static function register(Panel $panel): Panel
    {
        return $panel
            // area_health, area_water… for labels such as a task's kind.
            ->colors(collect(self::COLORS)->mapWithKeys(fn (string $hex, string $area) => ["area_{$area}" => Color::hex($hex)])->all())
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): HtmlString => new HtmlString(
                '<link rel="stylesheet" href="'.e(Vite::asset('resources/css/panels.css')).'">'.self::styles(),
            ));
    }

    /** The area of the page at this address in the current panel, or null on dashboards and sign-in. */
    public static function ofPage(?string $slug): ?string
    {
        return $slug === null ? null : (self::PAGES[$slug] ?? self::menu()[$slug] ?? null);
    }

    private static function styles(): string
    {
        // Route names are filament.{panel}.resources.{slug}.{page} or filament.{panel}.pages.{slug}.
        $parts = explode('.', (string) request()->route()?->getName());
        $area = self::ofPage($parts[3] ?? null);
        $css = $area ? ':root{--area:'.self::COLORS[$area].'}' : '';
        foreach (self::menu() as $slug => $menuArea) {
            $css .= '.fi-sidebar-item-btn[href$="/'.$slug.'"]{--item-area:'.self::COLORS[self::PAGES[$slug] ?? $menuArea].'}';
        }

        return "<style>{$css}</style>";
    }

    /** @return array<string, string> area by page address, for every page in the panel's menu */
    private static function menu(): array
    {
        $panel = Filament::getCurrentPanel();
        if ($panel === null) {
            return [];
        }
        $menu = [];
        foreach ($panel->getResources() as $resource) {
            $group = property_exists($resource, 'navigationGroupKey') ? (new ReflectionClass($resource))->getStaticPropertyValue('navigationGroupKey') : null;
            $menu[$resource::getSlug()] = self::GROUPS[$group] ?? 'farms';
        }
        foreach ($panel->getPages() as $page) {
            $slug = $page::getSlug();
            if (isset(self::PAGES[$slug])) {
                $menu[$slug] = self::PAGES[$slug];
            }
        }

        return $menu;
    }
}
