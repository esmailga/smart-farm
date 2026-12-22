<?php

namespace App\Domains\Blueprints\Models;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ties a client's copy to the blueprint it came from. `base` is the blueprint as the client
 * last settled it, line by line: a line that differs from it now is waiting for the client
 * to take or leave.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $farm_id
 * @property BlueprintKind $kind
 * @property string $subject_id
 * @property string $source_id
 * @property array<string, mixed> $base
 * @property array<string, mixed>|null $applied
 * @property int $pending_count
 * @property string|null $notified_hash
 */
class BlueprintLink extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $fillable = [
        'organization_id', 'farm_id', 'kind', 'subject_id', 'source_id', 'base', 'applied', 'pending_count', 'notified_hash',
    ];

    protected $attributes = ['base' => '{}', 'pending_count' => 0];

    protected function casts(): array
    {
        return ['kind' => BlueprintKind::class, 'base' => 'array', 'applied' => 'array', 'pending_count' => 'integer'];
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class)->withoutGlobalScopes();
    }

    /** The client's record. */
    public function subject(): ?Model
    {
        return $this->kind->lines()->subject($this->kind, $this->subject_id);
    }

    /** The platform's record; null once it has been removed. */
    public function source(): ?Model
    {
        return $this->kind->lines()->source($this->kind, $this->source_id);
    }
}
