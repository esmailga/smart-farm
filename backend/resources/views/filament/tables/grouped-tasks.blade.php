@php
    use App\Support\Filament\GroupedTasksTable;
    use Filament\Actions\BulkAction;

    $groups = GroupedTasksTable::group($records);
    $columns = $table->getVisibleColumns();
    $recordActions = $table->getRecordActions();
    $hasRecordActions = count($recordActions) > 0;
    $livewire = $table->getLivewire();
    $livewireId = $livewire->getId();
    $isStackedOnMobile = $table->isStackedOnMobile();
    $colspan = count($columns) + ($hasRecordActions ? 1 : 0);
@endphp

<table @class([
    'fi-ta-table',
    'fi-ta-table-stacked-on-mobile' => $isStackedOnMobile,
    'sf-grouped-tasks-table',
])>
    <thead>
        <tr>
            @foreach ($columns as $column)
                <th scope="col" class="fi-ta-header-cell">
                    <span class="fi-ta-header-cell-label">{{ $column->getLabel() }}</span>
                </th>
            @endforeach
            @if ($hasRecordActions)
                <th scope="col" class="fi-ta-header-cell"></th>
            @endif
        </tr>
    </thead>
    <tbody class="fi-ta-records">
        @foreach ($groups as $farmGroup)
            <tr
                wire:key="{{ $livewireId }}.table.groups.farm.{{ md5($farmGroup['id']) }}"
                class="fi-ta-group-header-row sf-task-farm-row"
            >
                <td colspan="{{ $colspan }}" class="sf-task-farm-cell">
                    <div class="sf-task-farm-heading">
                        <h3 class="sf-task-farm-title"><bdi>{{ $farmGroup['name'] }}</bdi></h3>
                        <span class="sf-task-group-count">{{ $farmGroup['count'] }}</span>
                    </div>
                </td>
            </tr>
            @foreach ($farmGroup['categories'] as $category)
                <tr
                    wire:key="{{ $livewireId }}.table.groups.category.{{ md5($farmGroup['id'].'|'.$category['kind']) }}"
                    class="fi-ta-group-header-row sf-task-category-row"
                    style="--cat-area: {{ $category['color'] }};"
                >
                    <td colspan="{{ $colspan }}" class="sf-task-category-cell">
                        <div class="sf-task-category-heading">
                            <span class="sf-task-category-dot" aria-hidden="true"></span>
                            <h4 class="sf-task-category-title">{{ $category['label'] }}</h4>
                            <span class="sf-task-group-count">{{ count($category['records']) }}</span>
                        </div>
                    </td>
                </tr>
                @foreach ($category['records'] as $record)
                    @php
                        $recordKey = $table->getRecordKey($record);
                        $recordUrl = $table->getRecordUrl($record);
                        $visibleActions = [];
                        foreach ($recordActions as $action) {
                            $cloned = $action->getClone();
                            if (! $cloned instanceof BulkAction) {
                                $cloned->record($record);
                            }
                            if (! $cloned->isHidden()) {
                                $visibleActions[] = $cloned;
                            }
                        }
                    @endphp
                    <tr
                        wire:key="{{ $livewireId }}.table.records.{{ $recordKey }}"
                        @class([
                            'fi-ta-row',
                            'fi-clickable' => filled($recordUrl),
                        ])
                    >
                        @foreach ($columns as $column)
                            @php
                                $column->record($record);
                                $column->rowLoop($loop->parent);
                                $column->recordKey($recordKey);
                            @endphp
                            {!! $column->renderInTableCell(
                                recordUrl: $recordUrl,
                                isStackedOnMobile: $isStackedOnMobile,
                            ) !!}
                        @endforeach
                        @if ($hasRecordActions)
                            <td class="fi-ta-cell">
                                <div class="fi-ta-actions">
                                    @foreach ($visibleActions as $action)
                                        {{ $action }}
                                    @endforeach
                                </div>
                            </td>
                        @endif
                    </tr>
                @endforeach
            @endforeach
        @endforeach
    </tbody>
</table>
