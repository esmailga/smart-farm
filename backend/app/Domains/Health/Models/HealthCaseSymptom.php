<?php

namespace App\Domains\Health\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A symptom (root id) seen on a case: when it was reported (no examination) or at an examination.
 *
 * @property string $id
 * @property string $health_case_id
 * @property string|null $health_case_examination_id
 * @property string $symptom_id
 */
class HealthCaseSymptom extends Model
{
    use HasUuids;

    protected $fillable = ['health_case_id', 'health_case_examination_id', 'symptom_id'];
}
