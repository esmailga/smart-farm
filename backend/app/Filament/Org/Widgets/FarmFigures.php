<?php

namespace App\Filament\Org\Widgets;

use App\Domains\Analytics\Services\Dashboard\FarmDashboard;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Http\Presenters\FarmNavigation;
use App\Models\User;
use App\Support\Filament\AreaColors;
use App\Support\Localization\Locales;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Livewire\Attributes\Renderless;

/**
 * This organization's farms in figures, all together or one of them: the same figures, and for the
 * same people (owners and managers), as on the first page after signing in.
 */
class FarmFigures extends Widget
{
    protected static bool $isLazy = false;

    protected static bool $isDiscovered = false;

    protected string $view = 'filament.widgets.farm-figures';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return self::farms()->isNotEmpty();
    }

    /**
     * The page asks for these after it has opened, and again for each choice.
     *
     * @return array{chosen: array{organization: string, farm: string|null}, links: list<array{key: string, area: string, url: string}>, data: array<string, mixed>}
     */
    #[Renderless]
    public function figures(?string $farmId = null): array
    {
        $farms = self::farms();
        $farm = $farmId === null ? null : $farms->firstWhere('id', $farmId);
        abort_if($farms->isEmpty() || ($farmId !== null && $farm === null), 404);

        return [
            'chosen' => ['organization' => self::organization()->id, 'farm' => $farm?->id],
            'links' => $farm === null ? [] : app(FarmNavigation::class)->links(self::user(), $farm),
            'data' => app(FarmDashboard::class)->for(self::user(), self::organization(), $farm === null ? $farms : $farms->where('id', $farm->id)->values()),
        ];
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $farms = self::farms();
        $organization = self::organization();
        $locale = app()->getLocale();

        return ['page' => [
            'shared' => [
                'locale' => $locale,
                'dir' => Locales::direction($locale),
                'translations' => Arr::only(trans('web'), ['common', 'dashboard', 'analytics']),
                'areaColors' => AreaColors::COLORS,
            ],
            'scope' => [
                'id' => $organization->id,
                'name' => $organization->name,
                'farms' => $farms->map(fn (Farm $farm) => ['id' => $farm->id, 'name' => $farm->name])->all(),
            ],
            // The only farm is chosen from the start, so its cards can open its pages.
            'chosen' => ['organization' => $organization->id, 'farm' => $farms->count() === 1 ? $farms[0]->id : null],
        ]];
    }

    /** @return Collection<int, Farm> */
    private static function farms(): Collection
    {
        return app(FarmDashboard::class)->farms(self::user(), self::organization());
    }

    private static function user(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private static function organization(): Organization
    {
        $organization = Filament::getTenant();
        abort_unless($organization instanceof Organization, 404);

        return $organization;
    }
}
