<?php

namespace App\Filament\Org\Pages;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Health\Services\KnowledgeBase;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Concerns\HealthSchema;
use App\Filament\Org\Resources\HealthConditionResource;
use BackedEnum;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Pick a crop and the symptoms seen; the most likely conditions are ranked with what
 * matched and which telltale signs to check next. For owners, farm managers, doctors and
 * engineers (workers only report symptoms).
 *
 * @property-read Schema $form
 */
class SymptomChecker extends Page implements HasForms
{
    use InteractsWithForms;

    protected string $view = 'filament.pages.symptom-checker';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlassCircle;

    protected static ?int $navigationSort = 1;

    /** @var array<string, mixed> */
    public array $data = ['crop_id' => null, 'symptoms' => []];

    public static function getNavigationGroup(): ?string
    {
        return __('resources.groups.health');
    }

    public static function getNavigationLabel(): string
    {
        return __('web.symptom_checker.title');
    }

    public function getTitle(): string
    {
        return __('web.symptom_checker.title');
    }

    public static function canAccess(): bool
    {
        $organization = tenant();
        $user = auth()->user();

        return $organization instanceof Organization && $user !== null
            && app(AccessManager::class)->can($user, $organization, Permission::SymptomCheckerUse);
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        $organizationId = (string) tenant()->getTenantKey();

        return $schema->statePath('data')->components([
            Section::make()->schema([
                Select::make('crop_id')->label(__('fields.crop'))->placeholder(__('fields.any_crop'))
                    ->options(fn () => HealthSchema::cropOptions($organizationId))->live(),
                CheckboxList::make('symptoms')->label(__('fields.symptoms_seen'))->live()
                    ->helperText(__('web.symptom_checker.symptoms_help'))
                    ->options(fn ($get) => collect(app(KnowledgeBase::class)->symptomOptionsByPart($organizationId, $get('crop_id')))
                        ->flatMap(fn (array $items, string $part) => collect($items)->map(fn (string $name) => "{$name} · {$part}"))
                        ->all())
                    ->searchable()->bulkToggleable()->columns(2),
            ]),
        ]);
    }

    /** @return list<array{name: string, type: string, score: int, matched: list<string>, missing: list<string>, needs_review: bool, url: string}> */
    public function getResults(): array
    {
        $organizationId = (string) tenant()->getTenantKey();
        $results = app(KnowledgeBase::class)->check($organizationId, $this->data['crop_id'] ?? null, array_values($this->data['symptoms'] ?? []));

        return array_map(fn (array $r) => [
            'name' => $r['condition']->name,
            'type' => $r['condition']->type->getLabel(),
            'score' => $r['score'],
            'matched' => $r['matched'],
            'missing' => $r['missing'],
            'needs_review' => $r['condition']->needs_review,
            'url' => HealthConditionResource::getUrl('view', ['record' => $r['condition']]),
        ], $results);
    }
}
