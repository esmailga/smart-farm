<?php

namespace App\Domains\Farms\Services;

use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Enums\PlantStatus;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Plant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Creates many plants at once (grid generator, file import) and enforces the
 * package's plant limit. Rows are inserted in chunks without model events, so
 * each batch writes one activity log entry instead of thousands.
 */
class PlantPlacement
{
    public const MAX_BATCH = 20_000;

    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly TagCodeGenerator $tags,
    ) {}

    /** Agreed rule: a farm is capped only when its package or an add-on sets a max plants value. */
    public function assertCanAdd(Farm $farm, int $count, string $field = 'plants'): void
    {
        $limit = $this->entitlements->definedLimit($farm, FeatureCode::MaxPlants);
        if ($limit === null) {
            return;
        }

        $current = Plant::query()->withoutGlobalScopes()->where('farm_id', $farm->getKey())->whereNull('deleted_at')->count();
        if ($current + $count > $limit) {
            throw ValidationException::withMessages([$field => __('messages.plant_limit_reached', [
                'limit' => $limit,
                'available' => max(0, $limit - $current),
            ])]);
        }
    }

    /** @return array{limit: int|null, used: int} */
    public function usage(Farm $farm): array
    {
        return [
            'limit' => $this->entitlements->definedLimit($farm, FeatureCode::MaxPlants),
            'used' => Plant::query()->withoutGlobalScopes()->where('farm_id', $farm->getKey())->whereNull('deleted_at')->count(),
        ];
    }

    /**
     * Crop ids must already be checked (CropCatalogue) by the caller.
     *
     * @param  list<array{longitude: float, latitude: float, tag_code?: string|null, land_unit_id?: string|null, crop_id?: string|null, crop_variety_id?: string|null, rootstock_id?: string|null,
     *     row_no?: int|null, position_no?: int|null, status?: string|null, planted_at?: string|null, notes?: string|null}>  $rows
     * @return array{batch_id: string, count: int}
     */
    public function insert(Farm $farm, array $rows, string $source, ?string $defaultLandUnitId = null): array
    {
        if ($rows === []) {
            throw ValidationException::withMessages(['plants' => __('messages.nothing_to_place')]);
        }
        if (count($rows) > self::MAX_BATCH) {
            throw ValidationException::withMessages(['plants' => __('messages.too_many_plants', ['max' => self::MAX_BATCH])]);
        }

        $this->assertCanAdd($farm, count($rows));

        $batchId = (string) Str::uuid7();
        $missing = count(array_filter($rows, fn (array $r) => blank($r['tag_code'] ?? null)));
        $codes = $missing > 0 ? $this->tags->generateMany($missing, $farm->organization_id) : [];
        $now = now();

        DB::transaction(function () use ($farm, $rows, $defaultLandUnitId, $batchId, &$codes, $now, $source): void {
            foreach (array_chunk($rows, 1000) as $chunk) {
                $values = array_map(function (array $row) use ($farm, $defaultLandUnitId, $batchId, &$codes, $now): array {
                    $lon = (float) $row['longitude'];
                    $lat = (float) $row['latitude'];

                    return [
                        'id' => (string) Str::uuid7(),
                        'organization_id' => $farm->organization_id,
                        'farm_id' => $farm->getKey(),
                        'land_unit_id' => $row['land_unit_id'] ?? $defaultLandUnitId,
                        'crop_id' => $row['crop_id'] ?? null,
                        'crop_variety_id' => $row['crop_variety_id'] ?? null,
                        'rootstock_id' => $row['rootstock_id'] ?? null,
                        'tag_code' => blank($row['tag_code'] ?? null) ? array_shift($codes) : TagCodeGenerator::normalize($row['tag_code']),
                        // Floats only (cast above), so the expression cannot carry user text.
                        'location' => DB::raw(sprintf('ST_SetSRID(ST_MakePoint(%.8F, %.8F), 4326)', $lon, $lat)),
                        'row_no' => $row['row_no'] ?? null,
                        'position_no' => $row['position_no'] ?? null,
                        'status' => $row['status'] ?? PlantStatus::Healthy->value,
                        'planted_at' => $row['planted_at'] ?? null,
                        'notes' => $row['notes'] ?? null,
                        'import_batch_id' => $batchId,
                        'sync_version' => DB::raw("nextval('sync_version_seq')"),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }, $chunk);

                DB::table('plants')->insert($values);
            }

            $this->assignContainingUnits($farm, $batchId);
            // New banana mats start with one mother stem.
            app(PlantStems::class)->seedMothers($farm, batchId: $batchId);

            activity('model')
                ->performedOn($farm)
                ->causedBy(auth()->user())
                ->withProperties(['batch_id' => $batchId, 'count' => count($rows), 'source' => $source])
                ->event('plants_placed')
                ->log('plants_placed');
        });

        return ['batch_id' => $batchId, 'count' => count($rows)];
    }

    /**
     * Moves plants to new positions (dragged on the map). A plant that leaves the
     * area it belongs to joins the smallest area around its new spot; plants on a
     * row (a line) stay on that row. Returns the number of plants moved.
     *
     * @param  list<array{id: string, longitude: float|int|string, latitude: float|int|string}>  $positions
     */
    public function move(Farm $farm, array $positions): int
    {
        if ($positions === []) {
            return 0;
        }

        return DB::transaction(function () use ($farm, $positions): int {
            $values = implode(', ', array_fill(0, count($positions), '(?::uuid, ?::double precision, ?::double precision)'));
            $bindings = [];
            foreach ($positions as $position) {
                array_push($bindings, $position['id'], (float) $position['longitude'], (float) $position['latitude']);
            }

            $moved = DB::update(<<<SQL
                UPDATE plants p
                SET location = ST_SetSRID(ST_MakePoint(v.lon, v.lat), 4326),
                    updated_at = now(),
                    sync_version = nextval('sync_version_seq')
                FROM (VALUES {$values}) AS v(id, lon, lat)
                WHERE p.id = v.id AND p.farm_id = ? AND p.deleted_at IS NULL
                SQL, [...$bindings, $farm->getKey()]);

            // Left their (area-shaped) unit: find the new one.
            DB::update(<<<'SQL'
                UPDATE plants p SET land_unit_id = NULL
                FROM land_units lu
                WHERE lu.id = p.land_unit_id AND p.farm_id = ? AND p.id = ANY(?::uuid[])
                  AND ST_Dimension(lu.geometry) = 2 AND NOT ST_Covers(lu.geometry, p.location)
                SQL, [$farm->getKey(), '{'.implode(',', array_column($positions, 'id')).'}']);
            $this->assignContainingUnits($farm);

            activity('model')
                ->performedOn($farm)
                ->causedBy(auth()->user())
                ->withProperties(['ids' => array_column($positions, 'id'), 'count' => $moved])
                ->event('plants_moved')
                ->log('plants_moved');

            return $moved;
        });
    }

    /**
     * Plants without a land unit get the smallest area that contains them
     * (e.g. the block rather than the field).
     */
    public function assignContainingUnits(Farm $farm, ?string $batchId = null, ?string $plantId = null): void
    {
        $sql = <<<'SQL'
            UPDATE plants p SET land_unit_id = (
                SELECT lu.id FROM land_units lu
                WHERE lu.farm_id = p.farm_id AND lu.deleted_at IS NULL
                  AND ST_Dimension(lu.geometry) = 2 AND ST_Covers(lu.geometry, p.location)
                ORDER BY lu.area_m2 ASC NULLS LAST LIMIT 1
            )
            WHERE p.farm_id = ? AND p.land_unit_id IS NULL AND p.location IS NOT NULL AND p.deleted_at IS NULL
            SQL;
        $bindings = [$farm->getKey()];

        if ($batchId !== null) {
            $sql .= ' AND p.import_batch_id = ?';
            $bindings[] = $batchId;
        }
        if ($plantId !== null) {
            $sql .= ' AND p.id = ?';
            $bindings[] = $plantId;
        }

        DB::update($sql, $bindings);
    }
}
