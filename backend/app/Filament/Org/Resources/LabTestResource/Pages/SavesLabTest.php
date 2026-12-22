<?php

namespace App\Filament\Org\Resources\LabTestResource\Pages;

use App\Domains\Analysis\Models\LabTest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** How the create and edit pages both run the service. */
trait SavesLabTest
{
    /**
     * Shows a rule the service refuses next to the form's own errors.
     *
     * @param  callable(): LabTest  $save
     */
    private function saveOrFail(callable $save): LabTest
    {
        try {
            return DB::transaction($save);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn (array $m, string $key) => ["data.{$key}" => $m])->all());
        }
    }
}
