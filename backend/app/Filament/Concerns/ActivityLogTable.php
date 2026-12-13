<?php

namespace App\Filament\Concerns;

use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Shared read-only activity log listing for the admin and organization panels. */
final class ActivityLogTable
{
    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('causer'))
            ->columns([
                TextColumn::make('created_at')->label(__('fields.created_at'))->dateTime()->sortable(),
                TextColumn::make('causer.name')->label(__('fields.user'))->placeholder(__('fields.system'))->searchable(),
                TextColumn::make('event')->label(__('fields.event'))->badge()
                    ->formatStateUsing(fn (?string $state) => $state ? __('activity.events.'.$state) : '-'),
                TextColumn::make('subject_type')->label(__('fields.subject'))
                    ->formatStateUsing(fn (?string $state) => $state ? class_basename($state) : '-'),
                TextColumn::make('subject_id')->label(__('fields.id'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('channel')->label(__('fields.channel'))->badge()
                    ->formatStateUsing(fn (?string $state) => $state ? __('activity.channels.'.$state) : '-'),
                TextColumn::make('ip_address')->label(__('fields.ip_address'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('event')->label(__('fields.event'))->options(fn () => __('activity.events')),
                SelectFilter::make('channel')->label(__('fields.channel'))->options(fn () => __('activity.channels')),
                Filter::make('created_at')
                    ->schema([
                        DatePicker::make('from')->label(__('fields.from')),
                        DatePicker::make('until')->label(__('fields.until')),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('created_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextEntry::make('created_at')->label(__('fields.created_at'))->dateTime(),
            TextEntry::make('causer.name')->label(__('fields.user'))->placeholder(__('fields.system')),
            TextEntry::make('event')->label(__('fields.event'))
                ->formatStateUsing(fn (?string $state) => $state ? __('activity.events.'.$state) : '-'),
            TextEntry::make('description')->label(__('fields.description')),
            TextEntry::make('subject_type')->label(__('fields.subject')),
            TextEntry::make('subject_id')->label(__('fields.id')),
            TextEntry::make('ip_address')->label(__('fields.ip_address'))->placeholder('-'),
            TextEntry::make('user_agent')->label(__('fields.user_agent'))->placeholder('-'),
            KeyValueEntry::make('properties.old')->label(__('fields.old_values'))->columnSpanFull(),
            KeyValueEntry::make('properties.attributes')->label(__('fields.new_values'))->columnSpanFull(),
        ]);
    }
}
