<?php

namespace App\Support\Filament;

use App\Domains\Farms\Models\Farm;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Models\Task;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Orders and groups Filament task tables by farm heading, then by task category subheading
 * inside each farm, while keeping all Filament table features (filters, search, pagination, actions).
 */
final class GroupedTasksTable
{
    /**
     * Orders tasks by farm name, then category label in the active language, so records on each
     * page stay grouped under their farm heading and category subheading.
     *
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    public static function orderQuery(Builder $query): Builder
    {
        return $query
            ->orderBy(Farm::query()->withoutGlobalScopes()->select('name')->whereColumn('farms.id', 'tasks.farm_id'))
            ->orderBy('tasks.farm_id')
            ->orderByRaw(self::kindOrderSql());
    }

    /** Attaches the two-level grouped content layout to a Filament task table. */
    public static function apply(Table $table): Table
    {
        return $table->content(fn (Table $table) => view('filament.tables.grouped-tasks', [
            'table' => $table,
        ]));
    }

    /**
     * Groups an already-ordered page of tasks by farm, then by category within each farm,
     * preserving the record order within each category.
     *
     * @param  iterable<int, Task>  $records
     * @return list<array{
     *     id: string,
     *     name: string,
     *     count: int,
     *     categories: list<array{kind: string, label: string, color: string, records: list<Task>}>
     * }>
     */
    public static function group(iterable $records): array
    {
        $farms = [];

        foreach ($records as $record) {
            $farmId = (string) ($record->farm_id ?? '');
            if (! isset($farms[$farmId])) {
                $farms[$farmId] = [
                    'id' => $farmId,
                    'name' => $record->farm?->name ?? '—',
                    'count' => 0,
                    'categories' => [],
                ];
            }

            $kind = $record->kind instanceof TaskKind ? $record->kind : TaskKind::from((string) $record->kind);
            $kindKey = $kind->value;

            if (! isset($farms[$farmId]['categories'][$kindKey])) {
                $farms[$farmId]['categories'][$kindKey] = [
                    'kind' => $kindKey,
                    'label' => $kind->getLabel(),
                    'color' => AreaColors::COLORS[$kind->area()] ?? AreaColors::COLORS['tasks'],
                    'records' => [],
                ];
            }

            $farms[$farmId]['count']++;
            $farms[$farmId]['categories'][$kindKey]['records'][] = $record;
        }

        return array_values(array_map(
            fn (array $farm): array => [
                ...$farm,
                'categories' => array_values($farm['categories']),
            ],
            $farms,
        ));
    }

    /** SQL CASE expression ordering TaskKind values alphabetically by their label in the current locale. */
    private static function kindOrderSql(): string
    {
        $cases = collect(TaskKind::cases())
            ->sortBy(fn (TaskKind $kind): string => Str::lower($kind->getLabel()))
            ->values();

        $whens = $cases->map(fn (TaskKind $kind, int $index): string => "WHEN '{$kind->value}' THEN {$index}")->implode(' ');

        return "CASE tasks.kind {$whens} ELSE {$cases->count()} END";
    }
}
