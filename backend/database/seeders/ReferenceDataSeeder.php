<?php

namespace Database\Seeders;

use App\Domains\Reference\Models\Unit;
use Illuminate\Database\Seeder;

/** Global units of measure. Idempotent: safe to run on every deploy. */
class ReferenceDataSeeder extends Seeder
{
    /** code => [dimension, en name, ar name, en symbol, ar symbol, factor to base, offset to base] */
    private const UNITS = [
        'kg' => ['mass', 'Kilogram', 'كيلوغرام', 'kg', 'كغ', '1', '0'],
        'g' => ['mass', 'Gram', 'غرام', 'g', 'غ', '0.001', '0'],
        't' => ['mass', 'Tonne', 'طن', 't', 'طن', '1000', '0'],
        'l' => ['volume', 'Litre', 'لتر', 'L', 'ل', '1', '0'],
        'ml' => ['volume', 'Millilitre', 'مليلتر', 'mL', 'مل', '0.001', '0'],
        'm3' => ['volume', 'Cubic metre', 'متر مكعب', 'm³', 'م³', '1000', '0'],
        'm' => ['length', 'Metre', 'متر', 'm', 'م', '1', '0'],
        'cm' => ['length', 'Centimetre', 'سنتيمتر', 'cm', 'سم', '0.01', '0'],
        'mm' => ['length', 'Millimetre', 'مليمتر', 'mm', 'مم', '0.001', '0'],
        'km' => ['length', 'Kilometre', 'كيلومتر', 'km', 'كم', '1000', '0'],
        'm2' => ['area', 'Square metre', 'متر مربع', 'm²', 'م²', '1', '0'],
        'ha' => ['area', 'Hectare', 'هكتار', 'ha', 'هكتار', '10000', '0'],
        'dunam' => ['area', 'Dunam', 'دونم', 'dunam', 'دونم', '1000', '0'],
        'feddan' => ['area', 'Feddan', 'فدان', 'feddan', 'فدان', '4200.83', '0'],
        'c' => ['temperature', 'Degree Celsius', 'درجة مئوية', '°C', '°م', '1', '0'],
        'f' => ['temperature', 'Degree Fahrenheit', 'درجة فهرنهايت', '°F', '°ف', '0.555555555556', '-17.777777777778'],
        'pcs' => ['count', 'Piece', 'قطعة', 'pcs', 'قطعة', '1', '0'],
        'dozen' => ['count', 'Dozen', 'دزينة', 'dozen', 'دزينة', '12', '0'],
        'h' => ['duration', 'Hour', 'ساعة', 'h', 'س', '1', '0'],
        'min' => ['duration', 'Minute', 'دقيقة', 'min', 'د', '0.016666666667', '0'],
        'day' => ['duration', 'Day', 'يوم', 'day', 'يوم', '24', '0'],
    ];

    public function run(): void
    {
        foreach (self::UNITS as $code => [$dimension, $nameEn, $nameAr, $symbolEn, $symbolAr, $factor, $offset]) {
            $unit = Unit::query()->firstOrNew(['organization_id' => null, 'code' => $code]);
            $unit->fill([
                'dimension' => $dimension,
                'name_translations' => ['en' => $nameEn, 'ar' => $nameAr],
                'symbol_translations' => ['en' => $symbolEn, 'ar' => $symbolAr],
                'to_base_factor' => $factor,
                'to_base_offset' => $offset,
                'is_base' => $factor === '1' && $offset === '0' && in_array($code, ['kg', 'l', 'm', 'm2', 'c', 'pcs', 'h'], true),
            ])->save();
        }
    }
}
