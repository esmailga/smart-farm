<?php

namespace App\Domains\Billing\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One platform-wide setting edited by the platform admin. The value is JSON.
 *
 * @property string $key
 * @property mixed $value
 */
class PlatformSetting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
