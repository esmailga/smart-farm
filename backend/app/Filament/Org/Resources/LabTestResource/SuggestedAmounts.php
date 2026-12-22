<?php

namespace App\Filament\Org\Resources\LabTestResource;

use App\Domains\Analysis\Enums\SuggestionStatus;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\LabTestSuggestion;
use App\Domains\Analysis\Services\AmountSuggestions;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Filament\Concerns\InventorySchema;
use App\Filament\Org\Resources\LabTestResource;
use Filament\Actions\Action;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/** The fertilizer amounts a reviewed test suggests, on the test's page. */
class SuggestedAmounts
{
    public static function section(): Section
    {
        return Section::make(__('sections.suggested_amounts'))->description(__('fields.suggested_amounts_help'))->key('suggested_amounts')
            ->visible(fn (LabTest $record) => Gate::allows('viewFarm', [FertilizationPlan::class, $record->farm]) && self::suggestions($record) !== [])
            ->schema(fn (LabTest $record) => array_map(fn (LabTestSuggestion $s) => TextEntry::make('suggestion_'.$s->id)
                ->label(self::title($s))->state(self::change($s))->badge()->color($s->status->getColor())
                ->belowContent(self::because($s)), self::suggestions($record)));
    }

    public static function decideAction(): Action
    {
        $waiting = fn (LabTest $record): array => array_values(array_filter(self::suggestions($record), fn (LabTestSuggestion $s) => $s->status === SuggestionStatus::Pending));

        return Action::make('decide_amounts')->label(__('actions.decide_amounts'))->icon(Heroicon::OutlinedScale)->color('warning')
            ->visible(fn (LabTest $record) => self::canDecide($record) && $waiting($record) !== [])
            ->modalSubmitActionLabel(__('actions.save_decisions'))
            ->schema(fn (LabTest $record) => array_map(fn (LabTestSuggestion $s) => Section::make(self::title($s))->description(self::because($s))->compact()->schema([
                ToggleButtons::make('decisions.'.$s->id)->label(self::change($s))->inline()
                    ->options([...($s->suggested() === null ? [] : [SuggestionStatus::Accepted->value => __('actions.accept_amount')]), SuggestionStatus::Left->value => __('actions.leave_amount')])
                    ->colors([SuggestionStatus::Accepted->value => 'success', SuggestionStatus::Left->value => 'gray'])
                    ->icons([SuggestionStatus::Accepted->value => Heroicon::OutlinedCheck, SuggestionStatus::Left->value => Heroicon::OutlinedXMark]),
            ]), $waiting($record)))
            ->action(function (LabTest $record, array $data, $livewire): void {
                abort_unless(self::canDecide($record), 403);
                $decisions = array_filter($data['decisions'] ?? []);
                if ($decisions === []) {
                    Notification::make()->warning()->title(__('messages.choose_amounts_first'))->send();

                    return;
                }
                $done = app(AmountSuggestions::class)->decide($record, auth()->user(), $decisions);
                $notice = Notification::make()->title(__('messages.amounts_decided', ['accepted' => $done['accepted'], 'left' => $done['left']]));
                $done['skipped'] > 0 ? $notice->warning()->body(__('messages.amounts_changed_meanwhile')) : $notice->success();
                $notice->send();
                $livewire->redirect(LabTestResource::getUrl('view', ['record' => $record]));
            });
    }

    private static function canDecide(LabTest $test): bool
    {
        return Gate::allows('manageFarm', [FertilizationPlan::class, $test->farm]) && app(AmountSuggestions::class)->available($test->farm);
    }

    /** @return list<LabTestSuggestion> */
    private static function suggestions(LabTest $test): array
    {
        return app(AmountSuggestions::class)->of($test)->all();
    }

    /** Fertilizer, when and for which trees, place and plan. Names can be in either language, so each keeps its own direction. */
    private static function title(LabTestSuggestion $s): string
    {
        return implode(' · ', array_map(fn (string $part) => "\u{2068}{$part}\u{2069}", array_filter([
            $s->line->item?->name, $s->line->schedule(),
            $s->amount === null ? null : ($s->amount->landUnit?->name ?? __('fields.whole_farm')), $s->line->plan?->name,
        ])));
    }

    /** "10 kg → 12 kg (+20%)", and what was decided. */
    private static function change(LabTestSuggestion $s): string
    {
        $unit = $s->unit ?? $s->amount?->unit;
        $before = InventorySchema::quantity($s->quantity_before ?? $s->amount?->quantity, $unit);
        $after = $s->quantity_after ?? $s->suggested();
        $text = match (true) {
            $s->percent === null => __('fields.amount_no_suggestion', ['before' => $before]),
            $after === null => __('fields.amount_left_as', ['before' => $before]),
            default => __('fields.amount_change', ['before' => $before, 'after' => InventorySchema::quantity($after, $unit),
                'percent' => "\u{2066}".((float) $s->percent > 0 ? '+' : '−').abs((float) $s->percent)."%\u{2069}"]),
        };

        return $s->status === SuggestionStatus::Pending ? $text : $s->status->getLabel().' · '.$text;
    }

    private static function because(LabTestSuggestion $s): string
    {
        return $s->why().($s->percent === null ? '. '.__('messages.amount_reasons_disagree') : '')
            .($s->decided_at === null ? '' : ' · '.__('fields.decided_by_on', ['name' => $s->decider?->name ?? '—', 'date' => $s->decided_at->translatedFormat('j F Y')]));
    }
}
