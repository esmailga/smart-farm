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

    /**
     * Yemeni local units. Sizes differ between regions, so they are adjustable:
     * the platform admin can change the default, and organizations and farms can
     * set their own. Defaults from the user's table; ذراع = 45 cm.
     *
     * @var array<string, array{string, string, string, string, string, string}>
     */
    private const LOCAL_UNITS = [
        'dhira' => ['length', 'Dhira (cubit)', 'ذراع', 'dhira', 'ذراع', '0.45'],
        'dhira2' => ['area', 'Square dhira', 'ذراع مربع', 'dhira²', 'ذراع²', '0.2025'],
        // لبنة: most common is صنعاء's; معاد is measured in it.
        'libnah_sanaani' => ['area', "Libnah Sana'ani (Sana'a)", 'اللبنة الصنعانية', 'libnah', 'لبنة', '44.44'],
        'libnah_dhamari' => ['area', 'Libnah Dhamari (Dhamar)', 'اللبنة الذمارية', 'libnah dhamari', 'لبنة ذمارية', '114.49'],
        'libnah_amrani' => ['area', 'Libnah Amrani (Amran)', 'اللبنة العمرانية', 'libnah amrani', 'لبنة عمرانية', '64'],
        // قصبة: square with sides of 4.5 m, 5.4 m and 7.5 m.
        'qasaba_ashari' => ['area', "Qasaba Ashariya (Ta'izz)", 'القصبة العشارية (التعزية)', 'qasaba ashariya', 'قصبة عشارية', '20.25'],
        'qasaba_hadawi' => ['area', "Qasaba Hadawiya (Ta'izz)", 'القصبة الهدوية (الاثنا عشرية)', 'qasaba hadawiya', 'قصبة هدوية', '29.16'],
        'qasaba_ibbi' => ['area', 'Qasaba Ibbiya (Ibb)', 'القصبة الإبية', 'qasaba ibbiya', 'قصبة إبية', '56.25'],
        // معاد: 100 لبنة صنعانية; تهامي = 98; جيزاني = 60 × 60 m.
        'maad' => ['area', "Ma'ad", 'المعاد', "ma'ad", 'معاد', '4444'],
        'maad_tihami' => ['area', "Ma'ad Tihami (Tihama & west coast)", 'المعاد التهامي', "ma'ad tihami", 'معاد تهامي', '4355.12'],
        'maad_jizani' => ['area', "Ma'ad Jizani", 'المعاد الجيزاني', "ma'ad jizani", 'معاد جيزاني', '3600'],
        // ربطة قات: a qat bundle. Weights vary from about 25 g to 750 g by area and sort,
        // so each organization or farm sets its own; 0.5 kg is a common size.
        'qat_bundle' => ['mass', 'Qat bundle (rabta)', 'ربطة قات', 'bundle', 'ربطة', '0.5'],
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

        foreach (self::LOCAL_UNITS as $code => [$dimension, $nameEn, $nameAr, $symbolEn, $symbolAr, $factor]) {
            $unit = Unit::query()->firstOrNew(['organization_id' => null, 'code' => $code]);
            $unit->fill([
                'dimension' => $dimension,
                'name_translations' => ['en' => $nameEn, 'ar' => $nameAr],
                'symbol_translations' => ['en' => $symbolEn, 'ar' => $symbolAr],
                'to_base_offset' => '0',
                'is_base' => false,
                'is_adjustable' => true,
            ]);
            // Re-seeding must not undo a size the platform admin has changed.
            if (! $unit->exists) {
                $unit->to_base_factor = $factor;
            }
            $unit->save();
        }
    }
}
