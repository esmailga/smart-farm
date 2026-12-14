<?php

namespace App\Filament\Concerns;

use App\Domains\Catalogue\Models\Crop;
use App\Domains\Health\Enums\AffectedPart;
use App\Domains\Health\Enums\ConditionType;
use App\Domains\Health\Enums\DoseUnit;
use App\Domains\Health\Enums\TreatmentKind;
use App\Domains\Health\Enums\TreatmentMethod;
use App\Domains\Health\Models\HealthCondition;
use App\Domains\Health\Models\HealthConditionSymptom;
use App\Domains\Health\Models\TreatmentLine;
use App\Domains\Health\Services\KnowledgeBase;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * Form fields, table columns and the read-only view shared by the admin and organization
 * screens of the health knowledge base. $organizationId is null in the admin panel
 * (global items only).
 */
final class HealthSchema
{
    /** @return list<mixed> */
    public static function symptomFields(?\Closure $codeRule = null): array
    {
        return [
            self::code($codeRule),
            Select::make('affected_part')->label(__('fields.affected_part'))->options(AffectedPart::class)->required(),
            TranslatableInputs::make('name')->columnSpanFull(),
            TranslatableInputs::make('description', required: false, textarea: true)->columnSpanFull(),
            self::image('symptoms'),
            TextInput::make('sort')->label(__('fields.sort'))->integer()->minValue(0)->default(0),
            Toggle::make('is_active')->label(__('fields.catalogue_active'))->helperText(__('fields.catalogue_active_help'))->default(true),
        ];
    }

    /** @return list<mixed> */
    public static function conditionFields(?string $organizationId, ?\Closure $codeRule = null, bool $admin = false): array
    {
        return array_values(array_filter([
            self::code($codeRule),
            Select::make('type')->label(__('fields.condition_type'))->options(ConditionType::class)->required(),
            TranslatableInputs::make('name')->columnSpanFull(),
            TextInput::make('scientific_name')->label(__('fields.scientific_name'))->maxLength(255),
            self::cropsField($organizationId),
            TranslatableInputs::make('description', required: false, textarea: true)->columnSpanFull(),
            TranslatableInputs::make('favourable_conditions', required: false, textarea: true)->columnSpanFull(),
            TranslatableInputs::make('management', required: false, textarea: true)->columnSpanFull(),
            Repeater::make('symptomLinks')->label(__('fields.condition_symptoms'))
                ->helperText(__('fields.condition_symptoms_help'))
                ->relationship()
                ->table([
                    TableColumn::make(__('fields.symptom'))->markAsRequired(),
                    TableColumn::make(__('fields.symptom_weight'))->markAsRequired()->width('14rem'),
                ])
                ->schema([
                    Select::make('symptom_id')->label(__('fields.symptom'))->required()->searchable()
                        ->options(fn () => self::symptomOptions($organizationId))
                        ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                    Select::make('weight')->label(__('fields.symptom_weight'))->required()
                        ->options(self::weightOptions())->default(3),
                ])
                ->columns(2)->columnSpanFull()->defaultItems(0)
                ->addActionLabel(__('actions.add_symptom')),
            self::image('conditions'),
            TextInput::make('sort')->label(__('fields.sort'))->integer()->minValue(0)->default(0),
            Toggle::make('is_active')->label(__('fields.catalogue_active'))->helperText(__('fields.catalogue_active_help'))->default(true),
            $admin ? Toggle::make('needs_review')->label(__('fields.needs_review'))->helperText(__('fields.needs_review_help')) : null,
        ]));
    }

    /** @return list<mixed> */
    public static function treatmentFields(?string $organizationId): array
    {
        return [
            Grid::make(2)->columnSpanFull()->schema([
                Select::make('kind')->label(__('fields.treatment_kind'))->options(TreatmentKind::class)->required()->live(),
                TextInput::make('sort')->label(__('fields.sort'))->integer()->minValue(0)->default(0),
            ]),
            TranslatableInputs::make('name')->columnSpanFull(),
            Repeater::make('lines')->label(__('fields.treatment_lines'))
                ->helperText(__('fields.treatment_lines_help'))
                ->relationship()
                ->schema([
                    TextInput::make('active_ingredient')->label(__('fields.active_ingredient'))->required()->maxLength(255),
                    Select::make('crop_id')->label(__('fields.crop'))->placeholder(__('fields.any_crop'))
                        ->options(fn () => self::cropOptions($organizationId)),
                    Select::make('method')->label(__('fields.treatment_method'))->options(TreatmentMethod::class)->required()
                        ->default(TreatmentMethod::Spray->value),
                    TextInput::make('dose_min')->label(__('fields.dose_min'))->numeric()->minValue(0),
                    TextInput::make('dose_max')->label(__('fields.dose_max'))->numeric()->minValue(0)
                        ->gte('dose_min'),
                    Select::make('dose_unit')->label(__('fields.dose_unit'))->options(DoseUnit::class)
                        ->requiredWith('dose_min,dose_max'),
                    TextInput::make('repeats')->label(__('fields.repeats'))->integer()->minValue(1)->maxValue(20),
                    TextInput::make('interval_days')->label(__('fields.interval_days'))->integer()->minValue(1)->maxValue(365),
                    TextInput::make('phi_days')->label(__('fields.phi_days'))->integer()->minValue(0)->maxValue(365)
                        ->helperText(__('fields.phi_days_typical_help')),
                ])
                ->columns(3)->columnSpanFull()->defaultItems(0)->orderColumn('sort')
                ->addActionLabel(__('actions.add_active_ingredient')),
            TranslatableInputs::make('notes', required: false, textarea: true)->columnSpanFull(),
        ];
    }

    /** Read-only page for a condition (organizations read global conditions here). */
    public static function conditionInfolist(?string $organizationId): array
    {
        $symptoms = fn () => app(KnowledgeBase::class)->symptoms($organizationId, withInactive: true);

        return [
            Section::make(__('sections.condition_details'))->columns(3)->schema([
                TextEntry::make('type')->label(__('fields.condition_type'))->badge(),
                TextEntry::make('scientific_name')->label(__('fields.scientific_name'))->placeholder('—')->extraAttributes(['dir' => 'ltr']),
                TextEntry::make('crops')->label(__('fields.crops'))->badge()
                    ->state(fn (HealthCondition $record) => self::cropNames($record, $organizationId) ?: [__('fields.any_crop')]),
                TextEntry::make('needs_review')->label(__('fields.review_state'))->badge()
                    ->state(fn (HealthCondition $record) => $record->needs_review ? __('fields.needs_review') : __('fields.reviewed'))
                    ->color(fn (HealthCondition $record) => $record->needs_review ? 'warning' : 'success'),
                ImageEntry::make('image_path')->label(__('fields.picture'))->disk('public')->visible(fn (HealthCondition $record) => $record->image_path !== null),
                TextEntry::make('description')->label(__('fields.description'))->placeholder('—')->columnSpanFull(),
                TextEntry::make('favourable_conditions')->label(__('fields.favourable_conditions'))->placeholder('—')->columnSpanFull(),
                TextEntry::make('management')->label(__('fields.management'))->placeholder('—')->columnSpanFull(),
            ]),
            Section::make(__('fields.condition_symptoms'))->schema([
                RepeatableEntry::make('symptomLinks')->hiddenLabel()->columns(3)
                    ->state(fn (HealthCondition $record) => $record->symptomLinks()->orderByDesc('weight')->get())
                    ->schema([
                        TextEntry::make('symptom_id')->label(__('fields.symptom'))
                            ->formatStateUsing(fn (string $state) => $symptoms()->get($state)?->name ?? '—'),
                        TextEntry::make('part')->label(__('fields.affected_part'))
                            ->state(fn (HealthConditionSymptom $record) => $symptoms()->get($record->symptom_id)?->affected_part->getLabel()),
                        TextEntry::make('weight')->label(__('fields.symptom_weight'))
                            ->formatStateUsing(fn (int $state) => self::weightOptions()[$state] ?? (string) $state),
                    ]),
            ]),
        ];
    }

    /** "Copper hydroxide · 2–3 g per litre · Spray · every 10 days × 3 · PHI 7 days (Mango)" */
    public static function lineSummary(TreatmentLine $line, ?string $organizationId): string
    {
        $parts = [$line->active_ingredient, $line->doseLabel(), $line->method->getLabel()];
        if ($line->interval_days !== null || $line->repeats !== null) {
            $parts[] = __('fields.repeat_summary', ['days' => $line->interval_days ?? '—', 'times' => $line->repeats ?? 1]);
        }
        if ($line->phi_days !== null) {
            $parts[] = __('fields.phi_summary', ['days' => $line->phi_days]);
        }
        $summary = implode(' · ', array_filter($parts));
        if ($line->crop_id !== null) {
            $summary .= ' ('.(self::cropOptions($organizationId)[$line->crop_id] ?? '—').')';
        }

        return $summary;
    }

    /** @return array<int, string> */
    public static function weightOptions(): array
    {
        $labels = (array) __('fields.symptom_weights');
        $options = [];
        foreach (range(HealthConditionSymptom::MIN_WEIGHT, HealthConditionSymptom::MAX_WEIGHT) as $weight) {
            $options[$weight] = $labels[$weight] ?? (string) $weight;
        }

        return $options;
    }

    /** @return array<string, string> root id => name */
    public static function symptomOptions(?string $organizationId): array
    {
        return app(KnowledgeBase::class)->symptoms($organizationId)
            ->map(fn ($s) => $s->name.' ('.$s->affected_part->getLabel().')')
            ->sort()->all();
    }

    /** @return array<string, string> root id => name */
    public static function cropOptions(?string $organizationId): array
    {
        return Crop::query()->visibleCatalogue($organizationId)->orderBy('sort')->get()
            ->mapWithKeys(fn (Crop $c) => [$c->rootId() => $c->name])->all();
    }

    /** @return list<string> */
    public static function cropNames(HealthCondition $condition, ?string $organizationId): array
    {
        $names = self::cropOptions($organizationId);

        return $condition->cropLinks()->pluck('crop_id')
            ->map(fn (string $id) => $names[$id] ?? null)->filter()->values()->all();
    }

    /** Crops the condition affects, saved as links; none = any crop. */
    public static function cropsField(?string $organizationId): Select
    {
        return Select::make('crop_ids')->label(__('fields.crops'))->multiple()
            ->helperText(__('fields.condition_crops_help'))
            ->options(fn () => self::cropOptions($organizationId))
            ->afterStateHydrated(fn (Select $component, ?HealthCondition $record) => $component->state(
                $record?->cropLinks()->pluck('crop_id')->all() ?? []
            ))
            ->dehydrated(false)
            ->saveRelationshipsUsing(function (HealthCondition $record, ?array $state): void {
                $state = array_values(array_unique($state ?? []));
                $record->cropLinks()->whereNotIn('crop_id', $state)->delete();
                $existing = $record->cropLinks()->pluck('crop_id')->all();
                foreach (array_diff($state, $existing) as $cropId) {
                    $record->cropLinks()->create(['crop_id' => $cropId]);
                }
            });
    }

    /** Latin scientific name kept left-to-right inside Arabic text. */
    public static function scientificName(HealthCondition $condition): ?HtmlString
    {
        return $condition->scientific_name ? new HtmlString('<bdi dir="ltr">'.e($condition->scientific_name).'</bdi>') : null;
    }

    public static function typeColumn(): TextColumn
    {
        return TextColumn::make('type')->label(__('fields.condition_type'))->badge()
            ->color(fn (HealthCondition $record) => match ($record->type) {
                ConditionType::Fungal, ConditionType::Bacterial, ConditionType::Viral => 'danger',
                ConditionType::Pest => 'warning',
                ConditionType::NutrientDeficiency, ConditionType::Physiological => 'info',
                ConditionType::Weed => 'gray',
            });
    }

    public static function reviewColumn(): IconColumn
    {
        return IconColumn::make('needs_review')->label(__('fields.needs_review'))->boolean()
            ->trueIcon('heroicon-o-exclamation-triangle')->falseIcon('heroicon-o-check-badge')
            ->trueColor('warning')->falseColor('success');
    }

    /** Translatable name search across both languages. */
    public static function nameSearch(string $table): \Closure
    {
        return fn (Builder $query, string $search) => $query->where(fn (Builder $q) => $q
            ->whereRaw("{$table}.name::text ILIKE ?", ['%'.$search.'%'])
            ->orWhere("{$table}.code", 'ILIKE', '%'.$search.'%'));
    }

    /**
     * Codes stay unique in what one organization sees (admin: among global items).
     *
     * @param  class-string<Model>  $model
     */
    public static function uniqueCode(string $model, bool $admin): \Closure
    {
        return fn (?Model $record) => function (string $attribute, mixed $value, \Closure $fail) use ($model, $admin, $record): void {
            $table = (new $model)->getTable();
            $query = $admin
                ? $model::query()->withoutGlobalScopes()->whereNull("{$table}.organization_id")->whereNull("{$table}.deleted_at")
                : $model::query()->visibleCatalogue();
            $taken = $query->where("{$table}.code", $value)
                ->when($record, fn ($q) => $q->where("{$table}.id", '!=', $record->getKey()))
                ->exists();
            if ($taken) {
                $fail(__('validation.unique', ['attribute' => __('fields.code')]));
            }
        };
    }

    private static function code(?\Closure $codeRule): TextInput
    {
        $locked = fn (?Model $record) => $record?->getAttribute('base_id') !== null;
        $code = TextInput::make('code')->label(__('fields.code'))->required()->maxLength(60)
            ->regex('/^[a-z0-9_]+$/')->helperText(__('fields.knowledge_code_help'))
            ->disabled($locked)->dehydrated(fn (?Model $record) => ! $locked($record));

        return $codeRule ? $code->rule($codeRule) : $code;
    }

    private static function image(string $directory): FileUpload
    {
        return FileUpload::make('image_path')->label(__('fields.picture'))
            ->disk('public')->directory("health/{$directory}")->visibility('public')
            ->image()->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])->maxSize(2048);
    }
}
