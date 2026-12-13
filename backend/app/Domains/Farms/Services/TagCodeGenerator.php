<?php

namespace App\Domains\Farms\Services;

use App\Domains\Farms\Models\Plant;
use Illuminate\Database\Eloquent\Builder;

/**
 * Short, readable plant tag codes such as "P7K2-M9QX".
 * The alphabet leaves out characters that are easily confused when read from a
 * label in the field (0/O, 1/I/L, 5/S, 8/B, 2/Z, U/V).
 */
class TagCodeGenerator
{
    public const ALPHABET = '34679ACDEFGHJKMNPQRTWXY';

    /** Uppercase, trimmed, inner spaces removed, so typed and scanned codes match. */
    public static function normalize(?string $code): string
    {
        return strtoupper((string) preg_replace('/\s+/u', '', trim((string) $code)));
    }

    public function generate(?string $organizationId = null): string
    {
        do {
            $code = 'P'.$this->random(3).'-'.$this->random(4);
        } while ($this->exists($code, $organizationId));

        return $code;
    }

    /**
     * Unique codes for a bulk insert, checked against the database in one query.
     *
     * @return list<string>
     */
    public function generateMany(int $count, ?string $organizationId = null): array
    {
        $codes = [];
        while (count($codes) < $count) {
            $batch = [];
            for ($i = count($codes); $i < $count; $i++) {
                $batch['P'.$this->random(3).'-'.$this->random(4)] = true;
            }
            $batch = array_diff_key($batch, array_flip($codes));
            $taken = $this->query($organizationId)->whereIn('tag_code', array_keys($batch))->pluck('tag_code')->all();
            $codes = [...$codes, ...array_keys(array_diff_key($batch, array_flip($taken)))];
        }

        return array_slice($codes, 0, $count);
    }

    private function random(int $length): string
    {
        $out = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < $length; $i++) {
            $out .= self::ALPHABET[random_int(0, $max)];
        }

        return $out;
    }

    private function exists(string $code, ?string $organizationId): bool
    {
        return $this->query($organizationId)->where('tag_code', $code)->exists();
    }

    /** @return Builder<Plant> */
    private function query(?string $organizationId)
    {
        $query = Plant::query()->withoutGlobalScopes()->whereNull('deleted_at');
        $organizationId ??= tenancy()->initialized ? tenant()->getTenantKey() : null;

        return $organizationId ? $query->where('organization_id', $organizationId) : $query;
    }
}
