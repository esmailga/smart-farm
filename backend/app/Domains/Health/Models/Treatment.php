<?php

namespace App\Domains\Health\Models;

use App\Domains\Health\Enums\TreatmentKind;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\HasTranslatableInputs;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A treatment option for a condition: active ingredients with dose ranges (chemical or
 * biological), or a farming practice (pruning, removing fallen fruit...).
 *
 * @property string $id
 * @property string $health_condition_id
 * @property string $name
 * @property TreatmentKind $kind
 * @property string|null $notes
 * @property int $sort
 */
class Treatment extends Model
{
    use HasSyncVersion, HasTranslatableInputs, HasUuids, LogsAllActivity;

    /** @var list<string> */
    public array $translatable = ['name', 'notes'];

    protected $fillable = ['health_condition_id', 'name', 'name_translations', 'kind', 'notes', 'notes_translations', 'sort'];

    protected $attributes = ['sort' => 0];

    protected function casts(): array
    {
        return [
            'kind' => TreatmentKind::class,
            'sort' => 'integer',
        ];
    }

    /** @return BelongsTo<HealthCondition, $this> */
    public function condition(): BelongsTo
    {
        return $this->belongsTo(HealthCondition::class, 'health_condition_id')->withoutGlobalScopes();
    }

    /** @return HasMany<TreatmentLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(TreatmentLine::class)->orderBy('sort');
    }
}
