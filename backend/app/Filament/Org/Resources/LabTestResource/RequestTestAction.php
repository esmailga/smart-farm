<?php

namespace App\Filament\Org\Resources\LabTestResource;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Services\SampleRequests;
use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Irrigation\Services\IrrigationSchedule;
use App\Filament\Concerns\CalendarSchema;
use App\Filament\Org\Resources\FertilizationPlanResource;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\IrrigationPlanResource;
use App\Filament\Org\Resources\LabTestResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Asks for a test and sends someone to take the sample, from the tests page or a health case. */
class RequestTestAction
{
    public static function make(?HealthCase $case = null): Action
    {
        $farmId = fn (Get $get): ?string => $case->farm_id ?? $get('farm_id');
        $kind = fn (Get $get) => LabTestResource::kind($get('kind'));

        return Action::make('request_test')->label(__('actions.request_test'))->icon(Heroicon::OutlinedBeaker)->color('gray')
            ->modalWidth('2xl')->modalSubmitActionLabel(__('actions.request_test'))
            ->visible(fn () => $case === null ? LabTestResource::farms('enterOnFarm') !== []
                : $case->status->isActive() && LabTestResource::canEnter($case->farm_id))
            ->schema([Grid::make(2)->schema([
                Select::make('kind')->label(__('fields.test_kind'))->options(AnalysisKind::class)->default(AnalysisKind::Soil->value)
                    ->required()->live()->selectablePlaceholder(false),
                Select::make('farm_id')->label(__('fields.farm'))->required()->live()->hidden($case !== null)
                    ->options(fn () => LabTestResource::farms('enterOnFarm'))->in(fn () => array_keys(LabTestResource::farms('enterOnFarm')))
                    ->default(fn () => count(LabTestResource::farms('enterOnFarm')) === 1 ? array_key_first(LabTestResource::farms('enterOnFarm')) : null)
                    ->afterStateUpdated(function ($set): void {
                        $set('land_unit_id', null);
                        $set('irrigation_asset_id', null);
                        $set('assignee_ids', []);
                    }),
                DatePicker::make('due_on')->label(__('fields.due_on'))->minDate(fn () => tenant()->today()),
                Select::make('land_unit_id')->label(__('fields.section'))->placeholder(__('fields.whole_farm'))->searchable()->live()
                    ->default(fn () => $case ? self::area($case) : null)
                    ->options(fn (Get $get) => FertilizationPlanResource::sections($farmId($get)))
                    ->hidden(fn (Get $get) => $kind($get) === AnalysisKind::Water),
                Select::make('irrigation_asset_id')->label(__('fields.water_source'))->placeholder(__('fields.water_source_unknown'))
                    ->options(fn (Get $get) => IrrigationPlanResource::sources($farmId($get)))
                    ->visible(fn (Get $get) => $kind($get) === AnalysisKind::Water),
                Select::make('crop_id')->label(__('fields.crop'))->placeholder('—')->searchable()->default($case?->crop_id)
                    ->options(fn () => CalendarSchema::crops())->hidden(fn (Get $get) => $kind($get) === AnalysisKind::Water)
                    ->required(fn (Get $get) => $kind($get) === AnalysisKind::Leaf),
                TextInput::make('depth_from_cm')->label(__('fields.depth_from'))->integer()->minValue(0)->maxValue(500)
                    ->visible(fn (Get $get) => $kind($get) === AnalysisKind::Soil),
                TextInput::make('depth_to_cm')->label(__('fields.depth_to'))->integer()->minValue(1)->maxValue(500)
                    ->visible(fn (Get $get) => $kind($get) === AnalysisKind::Soil),
                TextInput::make('spots')->label(__('fields.spots'))->integer()->minValue(1)->maxValue(500)
                    ->hidden(fn (Get $get) => $kind($get) === AnalysisKind::Water),
                TextEntry::make('latest')->label(__('fields.latest_test'))->columnSpanFull()
                    ->state(fn (Get $get) => self::latest($farmId($get), $kind($get), $get('land_unit_id'))),
                Textarea::make('request_note')->label(__('fields.request_note'))->rows(2)->maxLength(2000)->columnSpanFull(),
                CheckboxList::make('assignee_ids')->label(__('fields.sample_takers'))->helperText(__('fields.sample_takers_help'))
                    ->columns(2)->columnSpanFull()->options(fn (Get $get) => self::samplers($farmId($get))),
            ])])
            ->action(function (array $data) use ($case): void {
                $user = auth()->user();
                abort_unless($user instanceof User, 403);
                $farm = Farm::query()->findOrFail($case->farm_id ?? $data['farm_id']);
                Gate::authorize('enterOnFarm', [LabTest::class, $farm]);
                ViewHealthCase::guard(fn () => app(SampleRequests::class)->request($farm, $user,
                    LabTestResource::kind($data['kind']) ?? AnalysisKind::Soil, $data, array_values($data['assignee_ids'] ?? []), $case));
                Notification::make()->success()->title(__('messages.lab_test_requested'))->send();
            });
    }

    /** The case's area, or the smallest area that holds all its plants. */
    private static function area(HealthCase $case): ?string
    {
        if ($case->land_unit_id) {
            return $case->land_unit_id;
        }
        $paths = DB::table('health_case_plants')->join('plants', 'plants.id', '=', 'health_case_plants.plant_id')
            ->where('health_case_id', $case->id)->distinct()->pluck('plants.land_unit_id')
            ->map(fn (?string $id) => $id ? app(IrrigationSchedule::class)->path([$id]) : [])->all();

        return $paths === [] ? null : (array_values(array_intersect(...[...$paths, $paths[0]]))[0] ?? null);
    }

    /** What is already known, so nobody asks for a test that was just done. */
    private static function latest(?string $farmId, ?AnalysisKind $kind, ?string $unitId): string
    {
        $farm = $farmId ? Farm::query()->find($farmId) : null;
        $test = $farm && $kind ? app(SampleRequests::class)->latest($farm, $kind, $unitId) : null;

        return $test?->sampled_on ? "\u{2068}{$test->place()}\u{2069} · ".$test->sampled_on->translatedFormat('j F Y').' · '.__('enums.lab_test_state.'.$test->state())
            : __('fields.no_test_yet');
    }

    /** @return array<string, string> */
    private static function samplers(?string $farmId): array
    {
        $farm = $farmId ? Farm::query()->find($farmId) : null;

        return $farm ? app(SampleRequests::class)->samplers($farm)->pluck('name', 'id')->all() : [];
    }
}
