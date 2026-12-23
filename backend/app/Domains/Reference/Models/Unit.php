<?php

namespace App\Domains\Reference\Models;

use App\Domains\Reference\Enums\Dimension;
use App\Support\Concerns\HasTranslatableInputs;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Unit of measure. Global units have organization_id = null; organizations can add
 * their own (e.g. a local land or packing unit) without changing the global list.
 *
 * value_in_base_unit = value * to_base_factor + to_base_offset
 *
 * @property string $id
 * @property string|null $organization_id
 * @property string $code
 * @property Dimension $dimension
 * @property string $to_base_factor
 * @property string $to_base_offset
 * @property bool $is_base
 * @property bool $is_adjustable
 */
class Unit extends Model
{
    use HasTranslatableInputs, HasUuids, LogsAllActivity;

    /** @var list<string> */
    public array $translatable = ['name', 'symbol'];

    protected $fillable = ['name_translations', 'symbol_translations',
        'organization_id', 'code', 'dimension', 'name', 'symbol', 'to_base_factor', 'to_base_offset', 'is_base', 'is_adjustable',
    ];

    /** How a unit's code is written in the reader's language, such as "كغ" for "kg". */
    public static function symbolOf(string $code): string
    {
        static $symbols = [];

        return $symbols[$code.app()->getLocale()] ??= (string) (self::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->first()?->symbol ?? $code);
    }

    protected function casts(): array
    {
        return [
            'dimension' => Dimension::class,
            'to_base_factor' => 'string',
            'to_base_offset' => 'string',
            'is_base' => 'boolean',
            'is_adjustable' => 'boolean',
        ];
    }
}
