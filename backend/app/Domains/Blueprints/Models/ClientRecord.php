<?php

namespace App\Domains\Blueprints\Models;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Lines\BlueprintLines;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Read-only list of everything clients wrote or changed themselves: crops, varieties,
 * rootstocks, crop calendars, fertilization and irrigation plans. For the platform's admins.
 *
 * @property string $id
 * @property BlueprintKind $kind
 * @property string $organization_id
 * @property string|null $farm_id
 * @property string $crop_id
 * @property string|null $name
 * @property string|null $source_id
 * @property Carbon|null $changed_at
 */
class ClientRecord extends Model
{
    protected $table = 'client_records';

    protected $keyType = 'string';

    public $incrementing = false;

    protected function casts(): array
    {
        return ['kind' => BlueprintKind::class, 'changed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::addGlobalScope('records', fn (Builder $query) => $query->fromSub(self::records(), 'client_records'));
    }

    /** The client's record itself. */
    public function subject(): ?Model
    {
        return $this->kind->lines()->subject($this->kind, $this->id);
    }

    public function link(): ?BlueprintLink
    {
        return BlueprintLink::query()->withoutGlobalScopes()->where('kind', $this->kind)->where('subject_id', $this->id)->first();
    }

    /** Catalogue names are stored in both languages, plan names in one; calendars have none. */
    public function title(): ?string
    {
        return $this->name === null ? null : (BlueprintLines::translated(json_decode($this->name, true) ?? $this->name));
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<Crop, $this> */
    public function crop(): BelongsTo
    {
        return $this->belongsTo(Crop::class)->withoutGlobalScopes();
    }

    private static function records(): QueryBuilder
    {
        $select = fn (BlueprintKind $kind, string $table, string $crop, string $name, string $farm = 'null::uuid', ?string $lines = null): QueryBuilder => DB::table($table)
            ->leftJoin('blueprint_links as links', fn ($join) => $join->on('links.subject_id', "{$table}.id")->where('links.kind', $kind->value))
            ->whereNotNull("{$table}.organization_id")
            ->when($kind !== BlueprintKind::Calendar, fn (QueryBuilder $q) => $q->whereNull("{$table}.deleted_at"))
            ->selectRaw("{$table}.id, '{$kind->value}' as kind, {$table}.organization_id, {$farm} as farm_id, {$crop} as crop_id, {$name} as name, links.source_id, "
                .($lines === null ? "{$table}.updated_at" : "greatest({$table}.updated_at, (select max(l.updated_at) from {$lines} l where l.".str($table)->singular()."_id = {$table}.id)"
                    .($kind === BlueprintKind::Fertilization ? ', (select max(a.updated_at) from fertilization_plan_amounts a join fertilization_plan_lines l on l.id = a.fertilization_plan_line_id where l.fertilization_plan_id = fertilization_plans.id)' : '').')').' as changed_at');

        return $select(BlueprintKind::Crop, 'crops', 'coalesce(crops.base_id, crops.id)', 'crops.name::text')
            ->unionAll($select(BlueprintKind::Variety, 'crop_varieties', 'crop_varieties.crop_id', 'crop_varieties.name::text'))
            ->unionAll($select(BlueprintKind::Rootstock, 'rootstocks', 'rootstocks.crop_id', 'rootstocks.name::text'))
            ->unionAll($select(BlueprintKind::Calendar, 'crop_calendars', 'crop_calendars.crop_id', 'null::text', 'crop_calendars.farm_id', 'crop_calendar_stages'))
            ->unionAll($select(BlueprintKind::Fertilization, 'fertilization_plans', 'fertilization_plans.crop_id', 'fertilization_plans.name::text', 'fertilization_plans.farm_id', 'fertilization_plan_lines'))
            ->unionAll($select(BlueprintKind::Irrigation, 'irrigation_plans', 'irrigation_plans.crop_id', 'irrigation_plans.name::text', 'irrigation_plans.farm_id', 'irrigation_plan_lines'));
    }
}
