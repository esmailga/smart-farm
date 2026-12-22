<?php

namespace App\Filament\Org\Resources\BlueprintUpdateResource\Pages;

use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Services\AmountSuggestions;
use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Blueprints\Services\BlueprintNames;
use App\Domains\Blueprints\Services\BlueprintUpdates;
use App\Domains\Blueprints\Services\Change;
use App\Domains\Fertilization\Models\FertilizationPlanLine;
use App\Filament\Org\Resources\BlueprintUpdateResource;
use App\Filament\Org\Resources\CropCalendarResource;
use App\Filament\Org\Resources\CropResource;
use App\Filament\Org\Resources\CropVarietyResource;
use App\Filament\Org\Resources\FertilizationPlanResource;
use App\Filament\Org\Resources\IrrigationPlanResource;
use App\Filament\Org\Resources\RootstockResource;
use Filament\Actions\Action;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;

/**
 * One client's record against its changed blueprint: every changed line shows what the
 * blueprint said, what it says now and what the client has, to take or leave.
 *
 * @property-read Schema $form
 */
class ReviewBlueprintUpdate extends Page
{
    use InteractsWithRecord;

    protected static string $resource = BlueprintUpdateResource::class;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public function mount(int|string $record): void
    {
        $link = BlueprintLink::query()->findOrFail($record);
        abort_unless(Gate::allows('update', $link), 403);
        $this->record = $link;
        // An old notification: everything was decided since.
        if ($this->changes() === []) {
            app(BlueprintUpdates::class)->refresh($link);
            Notification::make()->info()->title(__('blueprints.nothing_waiting'))->send();
            $this->redirect(BlueprintUpdateResource::getUrl('index'));

            return;
        }
        $this->form->fill(['tokens' => $this->tokens(), 'decisions' => []]);
    }

    public function getTitle(): string|Htmlable
    {
        return app(BlueprintNames::class)->subject($this->link());
    }

    public function getSubheading(): ?string
    {
        return implode(' · ', array_filter([$this->link()->kind->getLabel(), $this->link()->farm?->name]));
    }

    public function getBreadcrumb(): string
    {
        return __('actions.review');
    }

    protected function getHeaderActions(): array
    {
        $resource = match ($this->link()->kind) {
            BlueprintKind::Crop => CropResource::class,
            BlueprintKind::Variety => CropVarietyResource::class,
            BlueprintKind::Rootstock => RootstockResource::class,
            BlueprintKind::Calendar => CropCalendarResource::class,
            BlueprintKind::Fertilization => FertilizationPlanResource::class,
            BlueprintKind::Irrigation => IrrigationPlanResource::class,
        };

        return [
            Action::make('take_all')->label(__('actions.take_all'))->color('gray')->action(fn () => $this->chooseAll(BlueprintUpdates::TAKE)),
            Action::make('leave_all')->label(__('actions.leave_all'))->color('gray')->action(fn () => $this->chooseAll(BlueprintUpdates::LEAVE)),
            Action::make('open_record')->label(__('actions.open_my_version'))->icon(Heroicon::OutlinedArrowTopRightOnSquare)->color('gray')
                // The doctor and engineer workspaces do not have every page of the organization's.
                ->url(fn () => $resource::getUrl('edit', ['record' => $this->link()->subject_id], panel: 'org')),
        ];
    }

    public function form(Schema $schema): Schema
    {
        $fromTests = $this->changedByTests();

        return $schema->statePath('data')->components(array_map(fn (Change $change) => Section::make($change->label)
            ->columns(3)->key($change->id)->schema([
                TextEntry::make('before_'.$change->id)->label(__('fields.blueprint_before'))->state($this->lines($change->before))->listWithLineBreaks()->placeholder(__('blueprints.not_there')),
                TextEntry::make('now_'.$change->id)->label(__('fields.blueprint_now'))->state($this->lines($change->now))->listWithLineBreaks()->placeholder(__('blueprints.taken_out'))->weight('medium'),
                TextEntry::make('yours_'.$change->id)->label(__('fields.your_version'))->state($this->lines($change->yours))->listWithLineBreaks()->placeholder(__('blueprints.not_there')),
                TextEntry::make('test_'.$change->id)->hiddenLabel()->color('warning')->columnSpanFull()->state($fromTests[$change->id] ?? null)->visible(isset($fromTests[$change->id])),
                ToggleButtons::make('decisions.'.$change->id)->hiddenLabel()->inline()->columnSpanFull()
                    ->options([BlueprintUpdates::TAKE => __('blueprints.take'), BlueprintUpdates::LEAVE => __('blueprints.leave')])
                    ->colors([BlueprintUpdates::TAKE => 'success', BlueprintUpdates::LEAVE => 'gray'])
                    ->icons([BlueprintUpdates::TAKE => Heroicon::OutlinedCheck, BlueprintUpdates::LEAVE => Heroicon::OutlinedXMark]),
            ]), $this->changes()));
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('help')->hiddenLabel()->state(__('blueprints.review_help')),
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')->footer([
                Actions::make([Action::make('save')->label(__('actions.save_decisions'))->submit('save')]),
            ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(Gate::allows('update', $this->link()), 403);
        $decisions = array_filter($this->form->getState()['decisions'] ?? []);
        if ($decisions === []) {
            Notification::make()->warning()->title(__('blueprints.choose_first'))->send();

            return;
        }

        // Tokens say which version of the blueprint the person was looking at.
        $tokens = $this->data['tokens'] ?? [];
        $result = app(BlueprintUpdates::class)->decide($this->link(), collect($decisions)
            ->map(fn (string $decision, string $id) => ['token' => (string) ($tokens[$id] ?? ''), 'decision' => $decision])->all());

        $skipped = count($decisions) - $result['taken'] - $result['left'];
        $notice = Notification::make()->title(__('blueprints.saved', ['taken' => $result['taken'], 'left' => $result['left']]));
        $skipped > 0 ? $notice->warning()->persistent()->body(__('blueprints.changed_again')) : $notice->success();
        $notice->send();

        $this->redirect($result['waiting'] > 0
            ? BlueprintUpdateResource::getUrl('review', ['record' => $this->link()])
            : BlueprintUpdateResource::getUrl('index'));
    }

    /** @return array<string, string> change id => note, for lines whose amount was accepted from a soil or leaf test */
    private function changedByTests(): array
    {
        if ($this->link()->kind !== BlueprintKind::Fertilization) {
            return [];
        }
        $lines = FertilizationPlanLine::query()->where('fertilization_plan_id', $this->link()->subject_id)->whereNotNull('blueprint_line_id')->pluck('blueprint_line_id', 'id');

        return collect(app(AmountSuggestions::class)->acceptedIn($lines->keys()->all()))->mapWithKeys(fn (LabTest $test, string $line) => [
            md5('line:'.$lines[$line]) => __('messages.amount_from_test', ['place' => "\u{2068}{$test->place()}\u{2069}", 'date' => $test->sampled_on?->translatedFormat('j F Y') ?? '']),
        ])->all();
    }

    private function chooseAll(string $decision): void
    {
        foreach (array_keys($this->data['tokens'] ?? []) as $id) {
            $this->data['decisions'][$id] = $decision;
        }
    }

    private function link(): BlueprintLink
    {
        /** @var BlueprintLink */
        return $this->getRecord();
    }

    /** @return list<Change> */
    private function changes(): array
    {
        return app(BlueprintUpdates::class)->changes($this->link());
    }

    /** @return array<string, string> change id => token */
    private function tokens(): array
    {
        return array_column($this->changes(), 'token', 'id');
    }

    /** @return list<string>|null */
    private function lines(?string $text): ?array
    {
        return $text === null ? null : explode("\n", $text);
    }
}
