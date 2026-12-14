<?php

namespace App\Domains\Health\Models;

use App\Domains\Catalogue\Concerns\SharedCatalogueItem;
use App\Domains\Health\Enums\ConditionType;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\HasTranslatableInputs;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * A disease, pest, nutrient deficiency, physiological disorder or weed, with its symptoms
 * (weighted, for the symptom checker), the crops it affects and treatment options.
 *
 * Global conditions are curated by the platform; organizations add their own or customise
 * a global one. A customised copy gets its own copy of the symptoms, crops and treatments.
 *
 * @property string $id
 * @property string $code
 * @property string $name
 * @property string|null $scientific_name
 * @property ConditionType $type
 * @property string|null $description
 * @property string|null $favourable_conditions
 * @property string|null $management
 * @property string|null $image_path
 * @property bool $needs_review
 * @property bool $is_active
 * @property int $sort
 */
class HealthCondition extends Model
{
    use HasSyncVersion, HasTranslatableInputs, HasUuids, LogsAllActivity, SharedCatalogueItem, SoftDeletes {
        SharedCatalogueItem::customizeFor as private copyRow;
    }

    /** @var list<string> */
    public array $translatable = ['name', 'description', 'favourable_conditions', 'management'];

    protected $fillable = [
        'organization_id', 'base_id', 'code', 'name', 'name_translations', 'scientific_name', 'type',
        'description', 'description_translations', 'favourable_conditions', 'favourable_conditions_translations',
        'management', 'management_translations', 'image_path', 'needs_review', 'is_active', 'sort',
    ];

    protected $attributes = [
        'is_active' => true,
        'needs_review' => false,
        'sort' => 0,
    ];

    protected function casts(): array
    {
        return [
            'type' => ConditionType::class,
            'needs_review' => 'boolean',
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /** @return HasMany<HealthConditionSymptom, $this> */
    public function symptomLinks(): HasMany
    {
        return $this->hasMany(HealthConditionSymptom::class);
    }

    /** @return HasMany<HealthConditionCrop, $this> */
    public function cropLinks(): HasMany
    {
        return $this->hasMany(HealthConditionCrop::class);
    }

    /** @return HasMany<Treatment, $this> */
    public function treatments(): HasMany
    {
        return $this->hasMany(Treatment::class)->orderBy('sort');
    }

    public function imageUrl(): ?string
    {
        return $this->image_path ? Storage::disk('public')->url($this->image_path) : null;
    }

    /** Copy a global condition into the organization, with its symptoms, crops and treatments. */
    public function customizeFor(string $organizationId): static
    {
        if (! $this->isGlobal()) {
            return $this;
        }

        return DB::transaction(function () use ($organizationId): static {
            $existing = static::query()->withoutGlobalScopes()
                ->where('organization_id', $organizationId)->where('base_id', $this->getKey())
                ->whereNull('deleted_at')->exists();
            $copy = $this->copyRow($organizationId);
            if ($existing) {
                return $copy;
            }

            foreach ($this->symptomLinks()->get() as $link) {
                $copy->symptomLinks()->create(['symptom_id' => $link->symptom_id, 'weight' => $link->weight]);
            }
            foreach ($this->cropLinks()->get() as $link) {
                $copy->cropLinks()->create(['crop_id' => $link->crop_id]);
            }
            foreach ($this->treatments()->with('lines')->get() as $treatment) {
                $treatmentCopy = $treatment->replicate(['id', 'health_condition_id', 'sync_version', 'created_at', 'updated_at']);
                $treatmentCopy->setAttribute('health_condition_id', $copy->getKey());
                $treatmentCopy->save();
                foreach ($treatment->lines as $line) {
                    $lineCopy = $line->replicate(['id', 'treatment_id', 'created_at', 'updated_at']);
                    $lineCopy->setAttribute('treatment_id', $treatmentCopy->getKey());
                    $lineCopy->save();
                }
            }

            return $copy;
        });
    }
}
