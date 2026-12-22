<?php

namespace App\Filament\Org\Resources\LabTestResource\Pages;

use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\LabTestFile;
use App\Domains\Analysis\Services\LabTests;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** What the create and edit pages do the same way: run the service and store the files. */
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

    /** @param array<string, mixed> $data */
    private function saveFiles(LabTest $test, User $user, array $data, bool $canEnter): void
    {
        $tests = app(LabTests::class);
        $remove = (array) ($data['remove_files'] ?? []);
        $photos = $this->uploads($data['photos'] ?? null);
        // Checked before any file is deleted, because a deleted file doesn't come back.
        if ($test->files()->where('type', LabTestFile::PHOTO)->whereNotIn('id', $remove)->count() + count($photos) > LabTests::MAX_PHOTOS) {
            throw ValidationException::withMessages(['photos' => __('messages.lab_test_too_many_photos', ['max' => LabTests::MAX_PHOTOS])]);
        }
        $test->files()->whereIn('id', $remove)->get()->each(fn (LabTestFile $file) => $tests->removeFile($file));

        $report = $this->uploads($data['report'] ?? null);
        if ($report !== [] && $canEnter) {
            $old = $test->files()->where('type', LabTestFile::REPORT)->get();
            $tests->addFiles($test, $user, LabTestFile::REPORT, [$report[0]]);
            $old->each(fn (LabTestFile $file) => $tests->removeFile($file));
        }
        $tests->addFiles($test, $user, LabTestFile::PHOTO, $photos);
    }

    /** @return list<UploadedFile> */
    private function uploads(mixed $state): array
    {
        return array_values(array_filter(is_array($state) ? $state : [$state], fn (mixed $file) => $file instanceof UploadedFile));
    }
}
