<?php

namespace App\Domains\Tasks\Models;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Fertilization\Models\FertilizationPlanLine;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Enums\TaskSource;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use App\Support\LocalDay;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Work for one or more workers on a farm (optionally one section). Each worker marks their
 * own part done; the task is done when every worker has finished.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $farm_id
 * @property string|null $land_unit_id
 * @property TaskKind $kind
 * @property string $title
 * @property string|null $description
 * @property Carbon|null $due_on
 * @property TaskStatus $status
 * @property TaskSource $source
 * @property string|null $fertilization_plan_line_id
 * @property string|null $equipment_id
 * @property string|null $lab_test_id
 * @property string|null $source_key
 * @property Carbon|null $completed_at
 * @property string|null $created_by
 * @property array<string, array{title: string, description: string|null}>|null $texts written by the system, by language
 */
class Task extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'land_unit_id', 'kind', 'title', 'description', 'due_on', 'repeat_every_days', 'status', 'source',
        'fertilization_plan_line_id', 'equipment_id', 'health_case_id', 'lab_test_id', 'source_key', 'completed_at', 'created_by', 'texts',
    ];

    protected $attributes = ['kind' => 'general', 'status' => 'open', 'source' => 'manual'];

    protected function casts(): array
    {
        return [
            'kind' => TaskKind::class, 'status' => TaskStatus::class, 'source' => TaskSource::class,
            'due_on' => 'date', 'completed_at' => 'datetime', 'repeat_every_days' => 'integer', 'texts' => 'array',
        ];
    }

    /** @return Attribute<string, string> */
    protected function title(): Attribute
    {
        return Attribute::make(...$this->inInterfaceLanguage('title'))->withoutObjectCaching();
    }

    /** @return Attribute<string|null, string|null> */
    protected function description(): Attribute
    {
        return Attribute::make(...$this->inInterfaceLanguage('description'))->withoutObjectCaching();
    }

    /**
     * A task the system wrote reads in the reader's language. Once someone rewrites the title or
     * the details, their words are shown to everyone; saving them unchanged keeps both languages.
     *
     * @return array{get: \Closure, set: \Closure} not an Attribute: Eloquent calls every method that returns one
     */
    private function inInterfaceLanguage(string $field): array
    {
        $read = function (mixed $value, array $attributes) use ($field): mixed {
            $texts = json_decode((string) ($attributes['texts'] ?? ''), true);

            return $texts[app()->getLocale()][$field] ?? $value;
        };

        return [
            'get' => $read,
            'set' => function (mixed $value, array $attributes) use ($field, $read): array {
                if (($attributes['texts'] ?? null) === null) {
                    return [$field => $value];
                }
                if ($read($attributes[$field] ?? null, $attributes) === $value) {
                    return [$field => $attributes[$field] ?? null];
                }
                $texts = array_map(fn (array $text) => array_diff_key($text, [$field => true]), json_decode($attributes['texts'], true));

                return [$field => $value, 'texts' => json_encode($texts, JSON_UNESCAPED_UNICODE)];
            },
        ];
    }

    /** @return HasMany<TaskAssignee, $this> */
    public function assignees(): HasMany
    {
        return $this->hasMany(TaskAssignee::class);
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<LandUnit, $this> */
    public function landUnit(): BelongsTo
    {
        return $this->belongsTo(LandUnit::class)->withoutGlobalScopes()->withTrashed();
    }

    /** @return BelongsTo<FertilizationPlanLine, $this> */
    public function planLine(): BelongsTo
    {
        return $this->belongsTo(FertilizationPlanLine::class, 'fertilization_plan_line_id');
    }

    /** @return BelongsTo<Equipment, $this> */
    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isOverdue(): bool
    {
        return $this->status === TaskStatus::Open && $this->due_on !== null && $this->due_on->isBefore(app(AccessManager::class)->farm($this->farm_id)?->today() ?? LocalDay::in(null));
    }
}
