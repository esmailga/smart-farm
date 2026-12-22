<?php

namespace App\Domains\Professionals\Models;

use App\Domains\Farms\Models\Farm;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Enums\RequestStatus;
use App\Domains\Professionals\Enums\RequestUrgency;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An organization asking the platform for a doctor or an engineer on some of its farms.
 * The platform admin assigns a vetted professional, who then joins the organization on
 * those farms.
 *
 * @property string $id
 * @property string $organization_id
 * @property ProfessionalType $type
 * @property RequestStatus $status
 * @property list<string> $farm_ids
 * @property string|null $crops
 * @property string $details
 * @property list<string>|null $needs
 * @property list<string>|null $health_case_ids
 * @property RequestUrgency $urgency
 * @property string|null $language
 * @property string|null $requested_by
 * @property string|null $vetted_professional_id
 * @property string|null $handled_by
 * @property Carbon|null $assigned_at
 * @property string|null $owner_note
 * @property string|null $platform_note
 * @property Carbon $created_at
 * @property-read VettedProfessional|null $professional
 * @property-read User|null $requester
 */
class ProfessionalRequest extends Model
{
    use BelongsToOrganization;
    use HasUuids;
    use LogsAllActivity;

    protected $fillable = [
        'organization_id', 'type', 'status', 'farm_ids', 'crops', 'details', 'needs', 'health_case_ids',
        'urgency', 'language', 'requested_by', 'vetted_professional_id', 'handled_by', 'assigned_at',
        'owner_note', 'platform_note',
    ];

    protected function casts(): array
    {
        return [
            'type' => ProfessionalType::class,
            'status' => RequestStatus::class,
            'urgency' => RequestUrgency::class,
            'farm_ids' => 'array',
            'needs' => 'array',
            'health_case_ids' => 'array',
            'assigned_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<VettedProfessional, $this> */
    public function professional(): BelongsTo
    {
        return $this->belongsTo(VettedProfessional::class, 'vetted_professional_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return Collection<int, Farm> */
    public function farms(): Collection
    {
        return Farm::query()->withoutGlobalScopes()->where('organization_id', $this->organization_id)
            ->whereIn('id', $this->farm_ids ?? [])->orderBy('name')->get();
    }
}
