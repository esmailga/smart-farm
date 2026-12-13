<?php

namespace App\Domains\Billing\Models;

use App\Support\Concerns\HasTranslatableInputs;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Shared base for sellable plans: packages and add-ons.
 *
 * @property string $id
 * @property string $code
 * @property string $price_monthly
 * @property string $price_yearly
 * @property string $currency
 * @property bool $is_active
 * @property int $sort
 */
abstract class Plan extends Model
{
    use HasTranslatableInputs, HasUuids, LogsAllActivity, SoftDeletes;

    /** @var list<string> */
    public array $translatable = ['name', 'description'];

    protected $fillable = ['name_translations', 'description_translations', 'code', 'name', 'description', 'price_monthly', 'price_yearly', 'currency', 'is_active', 'sort'];

    protected function casts(): array
    {
        return [
            'price_monthly' => 'decimal:2',
            'price_yearly' => 'decimal:2',
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }
}
