<?php

namespace App\Domains\Analysis\Models;

use App\Domains\Analysis\Enums\Level;
use App\Domains\Analysis\Enums\Measurement;
use App\Domains\Analysis\Enums\SuggestionStatus;
use App\Domains\Fertilization\Models\FertilizationPlanAmount;
use App\Domains\Fertilization\Models\FertilizationPlanLine;
use App\Models\User;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A change to one amount of a fertilization plan, suggested by a reviewed test. The plan
 * changes only when a person accepts it.
 *
 * @property string $id
 * @property string $lab_test_id
 * @property string $fertilization_plan_line_id
 * @property string|null $fertilization_plan_amount_id
 * @property list<array{measurement: string, level: string, percent: float|int}> $reasons
 * @property string|null $percent more (+) or less (−); null when the reasons disagree
 * @property SuggestionStatus $status
 * @property string|null $quantity_before
 * @property string|null $quantity_after
 * @property string|null $unit
 * @property string|null $decided_by
 * @property Carbon|null $decided_at
 * @property-read FertilizationPlanLine $line
 * @property-read FertilizationPlanAmount|null $amount
 */
class LabTestSuggestion extends Model
{
    use HasUuids, LogsAllActivity;

    protected $fillable = [
        'lab_test_id', 'fertilization_plan_line_id', 'fertilization_plan_amount_id', 'reasons', 'percent', 'status',
        'quantity_before', 'quantity_after', 'unit', 'decided_by', 'decided_at',
    ];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return [
            'reasons' => 'array',
            'percent' => 'decimal:2',
            'status' => SuggestionStatus::class,
            'quantity_before' => 'decimal:6',
            'quantity_after' => 'decimal:6',
            'decided_at' => 'datetime',
        ];
    }

    /** The new amount for what the plan says now. */
    public function suggested(): ?float
    {
        return $this->percent === null || $this->amount === null ? null
            : round((float) $this->amount->quantity * (1 + (float) $this->percent / 100), 3);
    }

    /** "Potassium (K): Low", for every reason. */
    public function why(): string
    {
        return implode(app()->getLocale() === 'ar' ? '، ' : ', ', array_map(fn (array $r) => Measurement::from($r['measurement'])->getLabel().': '.Level::from($r['level'])->getLabel(), $this->reasons));
    }

    /** @return BelongsTo<LabTest, $this> */
    public function test(): BelongsTo
    {
        return $this->belongsTo(LabTest::class, 'lab_test_id')->withoutGlobalScopes();
    }

    /** @return BelongsTo<FertilizationPlanLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(FertilizationPlanLine::class, 'fertilization_plan_line_id');
    }

    /** @return BelongsTo<FertilizationPlanAmount, $this> */
    public function amount(): BelongsTo
    {
        return $this->belongsTo(FertilizationPlanAmount::class, 'fertilization_plan_amount_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
