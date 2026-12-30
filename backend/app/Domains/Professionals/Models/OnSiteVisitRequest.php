<?php

namespace App\Domains\Professionals\Models;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Enums\RequestUrgency;
use App\Domains\Professionals\Enums\VisitRequestStatus;
use App\Domains\Professionals\Enums\VisitTimeSlot;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An organization requesting a physical on-site visit from a platform-provided
 * plant protection engineer (agricultural doctor) or agricultural engineer.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property string|null $land_unit_id
 * @property string|null $health_case_id
 * @property ProfessionalType $type
 * @property VisitRequestStatus $status
 * @property RequestUrgency $urgency
 * @property Carbon $preferred_date
 * @property VisitTimeSlot $preferred_time
 * @property string $details
 * @property list<string>|null $needs
 * @property string|null $contact_name
 * @property string|null $contact_phone
 * @property string|null $language
 * @property string|null $requested_by
 * @property string|null $preferred_professional_id
 * @property string|null $vetted_professional_id
 * @property Carbon|null $scheduled_for
 * @property string|null $handled_by
 * @property Carbon|null $completed_at
 * @property string|null $completed_by
 * @property string|null $visit_summary
 * @property string|null $platform_note
 * @property string|null $org_note
 * @property Carbon $created_at
 * @property-read Farm|null $farm
 * @property-read LandUnit|null $landUnit
 * @property-read HealthCase|null $healthCase
 * @property-read User|null $requester
 * @property-read VettedProfessional|null $preferredProfessional
 * @property-read VettedProfessional|null $professional
 * @property-read User|null $handler
 * @property-read User|null $completer
 */
class OnSiteVisitRequest extends Model
{
    use BelongsToOrganization;
    use HasUuids;
    use LogsAllActivity;

    protected $fillable = [
        'organization_id', 'farm_id', 'land_unit_id', 'health_case_id', 'type', 'status', 'urgency',
        'preferred_date', 'preferred_time', 'details', 'needs', 'contact_name', 'contact_phone', 'language',
        'requested_by', 'preferred_professional_id', 'vetted_professional_id', 'scheduled_for',
        'handled_by', 'completed_at', 'completed_by', 'visit_summary', 'platform_note', 'org_note',
    ];

    protected function casts(): array
    {
        return [
            'type' => ProfessionalType::class,
            'status' => VisitRequestStatus::class,
            'urgency' => RequestUrgency::class,
            'preferred_date' => 'date',
            'preferred_time' => VisitTimeSlot::class,
            'needs' => 'array',
            'scheduled_for' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<LandUnit, $this> */
    public function landUnit(): BelongsTo
    {
        return $this->belongsTo(LandUnit::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<HealthCase, $this> */
    public function healthCase(): BelongsTo
    {
        return $this->belongsTo(HealthCase::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<VettedProfessional, $this> */
    public function preferredProfessional(): BelongsTo
    {
        return $this->belongsTo(VettedProfessional::class, 'preferred_professional_id');
    }

    /** @return BelongsTo<VettedProfessional, $this> */
    public function professional(): BelongsTo
    {
        return $this->belongsTo(VettedProfessional::class, 'vetted_professional_id');
    }

    /** @return BelongsTo<User, $this> */
    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    /** @return BelongsTo<User, $this> */
    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }
}
