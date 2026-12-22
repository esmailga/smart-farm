<?php

namespace App\Domains\Analysis\Models;

use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The lab's report (photo or PDF) or a photo of the field.
 *
 * @property string $id
 * @property string $lab_test_id
 * @property string $type
 * @property string $disk
 * @property string $path
 * @property string $name
 * @property string $mime
 * @property int $size
 * @property string|null $uploaded_by
 */
class LabTestFile extends Model
{
    use HasUuids, LogsAllActivity;

    public const REPORT = 'report';

    public const PHOTO = 'photo';

    protected $fillable = ['lab_test_id', 'type', 'disk', 'path', 'name', 'mime', 'size', 'uploaded_by'];

    /** @return BelongsTo<LabTest, $this> */
    public function test(): BelongsTo
    {
        return $this->belongsTo(LabTest::class, 'lab_test_id');
    }
}
