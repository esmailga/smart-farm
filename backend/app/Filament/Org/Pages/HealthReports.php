<?php

namespace App\Filament\Org\Pages;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Services\HealthReports as Reports;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Resources\HealthCaseResource;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

/**
 * Plant health reports for one farm or all of them: cases by status, severity and
 * condition, how chosen diseases spread week by week (the base package follows two at a
 * time) and safety-interval compliance.
 *
 * @property-read Schema $form
 */
class HealthReports extends Page implements HasForms
{
    use InteractsWithForms;

    protected string $view = 'filament.pages.health-reports';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 5;

    /** @var array<string, mixed> */
    public array $data = ['farm_id' => null, 'from' => null, 'to' => null, 'conditions' => []];

    public static function getNavigationGroup(): ?string
    {
        return __('resources.groups.health');
    }

    public static function getNavigationLabel(): string
    {
        return __('web.health_reports.title');
    }

    public function getTitle(): string
    {
        return __('web.health_reports.title');
    }

    public static function canAccess(): bool
    {
        $organization = tenant();
        $user = auth()->user();

        return $organization instanceof Organization && $user !== null
            && app(AccessManager::class)->can($user, $organization, Permission::ReportsView)
            && static::farms() !== [];
    }

    /** @return array<string, string> farms whose cases the user may see */
    public static function farms(): array
    {
        return HealthCaseResource::visibleFarms();
    }

    public function mount(): void
    {
        $this->form->fill([
            'farm_id' => null,
            'from' => tenant()->today()->subDays(89)->toDateString(),
            'to' => tenant()->today()->toDateString(),
            'conditions' => [],
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make()->columns(3)->schema([
                Select::make('farm_id')->label(__('fields.farm'))->placeholder(__('web.health_reports.all_farms'))
                    ->options(fn () => static::farms())->live(),
                DatePicker::make('from')->label(__('fields.from'))->required()->live(),
                DatePicker::make('to')->label(__('fields.to'))->required()->live(),
            ]),
        ]);
    }

    private function from(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->data['from'] ?: tenant()->today()->subDays(89));
    }

    private function to(): CarbonImmutable
    {
        $to = CarbonImmutable::parse($this->data['to'] ?: now());

        return $to->lt($this->from()) ? $this->from() : $to;
    }

    /** @return list<string> */
    private function farmIds(): array
    {
        $farms = array_keys(static::farms());
        $chosen = $this->data['farm_id'] ?? null;

        return $chosen && in_array($chosen, $farms, true) ? [$chosen] : $farms;
    }

    private function farm(): ?Farm
    {
        $ids = $this->farmIds();

        return ($this->data['farm_id'] ?? null) && count($ids) === 1 ? Farm::query()->find($ids[0]) : null;
    }

    /** @return array<string, mixed> */
    public function getSummary(): array
    {
        return app(Reports::class)->summary((string) tenant()->getTenantKey(), $this->farmIds(), $this->from(), $this->to());
    }

    /** @return array<string, mixed> */
    public function getCompliance(): array
    {
        return app(Reports::class)->compliance($this->farmIds(), $this->from(), $this->to());
    }

    /** Spread needs one farm: its package decides how many conditions can be followed. */
    public function getSpreadLimit(): ?int
    {
        $farm = $this->farm();

        return $farm ? app(Reports::class)->spreadLimit($farm) : null;
    }

    public function toggleCondition(string $id): void
    {
        $chosen = array_values($this->data['conditions'] ?? []);
        if (in_array($id, $chosen, true)) {
            $this->data['conditions'] = array_values(array_diff($chosen, [$id]));

            return;
        }
        $limit = $this->getSpreadLimit();
        if ($limit !== null && count($chosen) >= $limit) {
            array_shift($chosen); // keep the newest choices within the package limit
        }
        $chosen[] = $id;
        $this->data['conditions'] = $chosen;
    }

    /** @return array{weeks: list<string>, series: list<array<string, mixed>>}|null */
    public function getSpread(): ?array
    {
        $farm = $this->farm();
        $conditions = array_values($this->data['conditions'] ?? []);
        if (! $farm || $conditions === []) {
            return null;
        }

        try {
            return app(Reports::class)->spread($farm, $conditions, $this->from(), $this->to());
        } catch (ValidationException) {
            $this->data['conditions'] = [];

            return null;
        }
    }

    public function updatedDataFarmId(): void
    {
        $this->data['conditions'] = [];
    }
}
