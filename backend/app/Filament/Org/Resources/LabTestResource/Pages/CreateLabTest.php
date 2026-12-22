<?php

namespace App\Filament\Org\Resources\LabTestResource\Pages;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Services\LabTests;
use App\Domains\Farms\Models\Farm;
use App\Filament\Org\Resources\LabTestResource;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class CreateLabTest extends CreateRecord
{
    use SavesLabTest;

    protected static string $resource = LabTestResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $farm = Farm::query()->findOrFail($data['farm_id']);
        Gate::authorize('collectOnFarm', [LabTest::class, $farm]);
        $kind = LabTestResource::kind($data['kind']) ?? AnalysisKind::Soil;
        // Someone who only takes samples can't slip in results.
        $canEnter = LabTestResource::canEnter($farm->id);

        return $this->saveOrFail(function () use ($farm, $user, $kind, $data, $canEnter): LabTest {
            $sample = $canEnter ? $data : [...$data, 'texture' => null];
            $test = app(LabTests::class)->create($farm, $user, $kind, $sample, $canEnter ? ($data['results'][$kind->value] ?? []) : null);
            $this->saveFiles($test, $user, $data, $canEnter);

            return $test;
        });
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
