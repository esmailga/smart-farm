<?php

namespace App\Filament\Org\Resources\LabTestResource\Pages;

use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Services\LabTests;
use App\Filament\Org\Resources\LabTestResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditLabTest extends EditRecord
{
    use SavesLabTest;

    protected static string $resource = LabTestResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var LabTest $test */
        $test = $this->getRecord();
        foreach ($test->results as $result) {
            $data['results'][$test->kind->value][$result->measurement->value] = [
                'value' => (string) (float) $result->value, 'method' => $result->method?->value,
            ];
        }

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var LabTest $record */

        return $this->saveOrFail(function () use ($record, $data): LabTest {
            return app(LabTests::class)->update($record, $data, $data['results'][$record->kind->value] ?? null, auth()->user());
        });
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
