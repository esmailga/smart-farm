<?php

namespace App\Domains\Calendar\Models;

use App\Domains\Catalogue\Models\GrowthStage;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $crop_calendar_id
 * @property string $growth_stage_id
 * @property int $starts_at
 * @property int $ends_at
 * @property int $sort
 * @property-read GrowthStage $stage
 */
class CropCalendarStage extends Model
{
    use HasUuids, LogsAllActivity;

    protected $fillable = ['crop_calendar_id', 'growth_stage_id', 'starts_at', 'ends_at', 'sort'];

    protected function casts(): array
    {
        return ['starts_at' => 'integer', 'ends_at' => 'integer', 'sort' => 'integer'];
    }

    /** @return BelongsTo<GrowthStage, $this> */
    public function stage(): BelongsTo
    {
        return $this->belongsTo(GrowthStage::class, 'growth_stage_id');
    }

    /** @return BelongsTo<CropCalendar, $this> */
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(CropCalendar::class, 'crop_calendar_id')->withoutGlobalScopes();
    }
}
