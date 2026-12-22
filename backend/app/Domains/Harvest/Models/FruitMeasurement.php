<?php

namespace App\Domains\Harvest\Models;

use App\Domains\Harvest\Enums\FruitColour;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One reading of a sample fruit: size, weight, colour, sugar (°Brix), defects and a photo.
 *
 * @property string $id
 * @property string $fruit_id
 * @property Carbon $measured_on
 * @property string|null $diameter_mm
 * @property string|null $length_mm
 * @property string|null $weight_g
 * @property FruitColour|null $colour
 * @property string|null $brix
 * @property string|null $defects
 * @property string|null $photo_path
 * @property int|null $photo_size
 * @property string|null $notes
 */
class FruitMeasurement extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity;

    protected $fillable = [
        'organization_id', 'fruit_id', 'measured_on', 'diameter_mm', 'length_mm', 'weight_g', 'colour', 'brix', 'defects',
        'photo_path', 'photo_size', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'measured_on' => 'date', 'colour' => FruitColour::class,
            'diameter_mm' => 'decimal:2', 'length_mm' => 'decimal:2', 'weight_g' => 'decimal:2', 'brix' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Fruit, $this> */
    public function fruit(): BelongsTo
    {
        return $this->belongsTo(Fruit::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
