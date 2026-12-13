<?php

namespace App\Domains\Billing\Models;

use App\Domains\Billing\Enums\FeatureType;
use App\Support\Concerns\HasTranslatableInputs;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $code
 * @property FeatureType $type
 */
class Feature extends Model
{
    use HasTranslatableInputs, HasUuids, LogsAllActivity;

    /** @var list<string> */
    public array $translatable = ['name', 'description'];

    protected $fillable = ['name_translations', 'description_translations', 'code', 'type', 'name', 'description'];

    protected function casts(): array
    {
        return ['type' => FeatureType::class];
    }
}
