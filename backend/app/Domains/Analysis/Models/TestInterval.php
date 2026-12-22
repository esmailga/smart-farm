<?php

namespace App\Domains\Analysis\Models;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Catalogue\Models\Crop;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How many months a kind of test stays current, for every crop or one crop. Set by the
 * platform's admins and used by every organization.
 *
 * @property string $id
 * @property AnalysisKind $kind
 * @property string|null $crop_id
 * @property int $months
 */
class TestInterval extends Model
{
    use HasUuids, LogsAllActivity;

    protected $fillable = ['kind', 'crop_id', 'months'];

    protected function casts(): array
    {
        return ['kind' => AnalysisKind::class, 'months' => 'integer'];
    }

    /** @return BelongsTo<Crop, $this> */
    public function crop(): BelongsTo
    {
        return $this->belongsTo(Crop::class)->withoutGlobalScopes();
    }
}
