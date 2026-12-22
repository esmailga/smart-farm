<?php

namespace Database\Seeders;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Models\PlanBlueprint;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Weather\Support\CropWeatherDefaults;
use Illuminate\Database\Seeder;

/**
 * Fertilizer and watering plans for the catalogue's crops, offered to clients from the start.
 * Their notes say that an agronomist should check them; an admin can switch any of them off.
 *
 * Amounts come from published guides, mostly from other countries: no rates for Yemen were
 * found. Each plan names its sources in its notes. Qat has no fertilizer plan, because no
 * published rate was found. Re-seeding only adds a plan the crop has never had.
 *
 * Guides give nutrients (N, P2O5, K2O); they are turned into the straight fertilizers below.
 * Water for vegetables and grown trees is Kc × ET0 × days between waterings, with the Kc the
 * app uses for water need and an ET0 of 5 mm a day (the average measured in Abyan is 5.1).
 */
class PlanBlueprintSeeder extends Seeder
{
    private const ET0_MM = 5;

    private const UREA = 0.46;              // N

    private const TRIPLE_SUPERPHOSPHATE = 0.46; // P2O5

    private const POTASSIUM_SULPHATE = 0.50;    // K2O

    private const PRODUCTS = [
        'n' => ['Urea (46% N)', 'يوريا (46% نيتروجين)', self::UREA],
        'p' => ['Triple superphosphate (46% P2O5)', 'سوبر فوسفات ثلاثي (46% P2O5)', self::TRIPLE_SUPERPHOSPHATE],
        'k' => ['Potassium sulphate (50% K2O)', 'سلفات البوتاسيوم (50% K2O)', self::POTASSIUM_SULPHATE],
        'npk' => ['NPK 15-15-15', 'سماد مركب 15-15-15', 1],
        'manure' => ['Well-rotted farmyard manure', 'سماد بلدي متحلل', 1],
    ];

    /** Mature trees: [first year watered by area, days between waterings, days at rest]. */
    private const TREES = [
        'mango' => [6, 10, 21], 'orange' => [6, 14, 21], 'tangerine' => [6, 14, 21], 'date_palm' => [4, 14, 14],
        'grape' => [3, 7, 21], 'coffee' => [4, 7, 14],
    ];

    /** Vegetables: days between waterings. */
    private const VEGETABLES = [
        'tomato' => 3, 'potato' => 3, 'onion' => 7, 'cucumber' => 3, 'sweet_pepper' => 4, 'zucchini' => 3, 'chili' => 4, 'carrot' => 4, 'eggplant' => 3,
    ];

    private const WATER_SOURCE = [
        'en' => 'Water worked out from the crop coefficients of FAO Irrigation and Drainage Paper 56 and an evaporation (ET0) of 5 mm a day, about the yearly average in Abyan. Give less in cool months and in the highlands, more in the hottest months, and take off rain. The amounts are what the crop uses: add for what your system loses.',
        'ar' => 'حُسب الماء من معاملات المحصول في ورقة الفاو 56 للري والصرف ومن تبخر (ET0) قدره 5 ملم في اليوم، وهو قريب من المتوسط السنوي في أبين. قلّل في الأشهر الباردة والمرتفعات، وزد في أشد الأشهر حرارة، واخصم المطر. الكميات هي ما يستهلكه المحصول، فأضف ما تفقده شبكة الري.',
    ];

    private const CHECK = [
        'en' => 'From published guides, not from trials in Yemen. An agronomist should check it, with a soil test, before use.',
        'ar' => 'من أدلة منشورة وليس من تجارب في اليمن. يجب أن يراجعها مهندس زراعي مع تحليل تربة قبل الاستخدام.',
    ];

    public function run(): void
    {
        foreach (array_keys(CropCalendarSeeder::CALENDARS) as $code) {
            $crop = Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->first();
            if (! $crop) {
                continue;
            }
            $en = $crop->getTranslation('name', 'en');
            $ar = $crop->getTranslation('name', 'ar');
            $fertilizer = $this->fertilizer($code);
            if ($fertilizer !== null) {
                $this->plan(BlueprintKind::Fertilization, $crop, ["{$en}: fertilizer", "تسميد {$ar}"], $fertilizer['notes'], $fertilizer['lines']);
            }
            $watering = $this->watering($code);
            $this->plan(BlueprintKind::Irrigation, $crop, ["{$en}: watering", "ري {$ar}"], $watering['notes'], $watering['lines']);
        }
    }

    /**
     * @param  array{0: string, 1: string}  $name
     * @param  array{en: string, ar: string}  $notes
     * @param  list<array<string, mixed>>  $lines
     */
    private function plan(BlueprintKind $kind, Crop $crop, array $name, array $notes, array $lines): void
    {
        // Also one that was removed: an admin who took a plan out does not want it back.
        if (PlanBlueprint::query()->withTrashed()->where('kind', $kind)->where('crop_id', $crop->id)->whereNull('crop_variety_id')->exists()) {
            return;
        }
        $stages = GrowthStage::query()->where('crop_id', $crop->id)->pluck('id', 'bbch_code');
        $plan = PlanBlueprint::query()->create([
            'kind' => $kind, 'crop_id' => $crop->id, 'name' => ['en' => $name[0], 'ar' => $name[1]],
            'notes' => ['en' => self::CHECK['en']."\n".$notes['en'], 'ar' => self::CHECK['ar']."\n".$notes['ar']],
            'is_active' => true,
        ]);
        foreach ($lines as $sort => $line) {
            $stage = $line['stage'] ?? null;
            unset($line['stage']);
            $plan->lines()->create([...$line, 'growth_stage_id' => $stage === null ? null : $stages[$stage], 'sort' => $sort]);
        }
    }

    /** @return array{notes: array{en: string, ar: string}, lines: list<array<string, mixed>>}|null */
    private function fertilizer(string $code): ?array
    {
        return match ($code) {
            'mango' => $this->mango(),
            'banana' => $this->banana(),
            'orange' => $this->citrus(179),
            'tangerine' => $this->citrus(207),
            'date_palm' => $this->datePalm(),
            'grape' => $this->grape(),
            'pomegranate' => $this->pomegranate(),
            'coffee' => $this->coffee(),
            'tomato' => $this->fruitVegetable($code, 200, 250, 250, [
                'en' => 'Season total 200-250-250 kg/ha N-P2O5-K2O (Tamil Nadu Agricultural University). Three quarters of the phosphorus goes in before planting.',
                'ar' => 'إجمالي الموسم 200-250-250 كجم/هكتار N-P2O5-K2O (جامعة تاميل نادو الزراعية). ثلاثة أرباع الفوسفور قبل الزراعة.',
            ]),
            'eggplant' => $this->fruitVegetable($code, 200, 150, 100, [
                'en' => 'Season total 200-150-100 kg/ha N-P2O5-K2O (Tamil Nadu Agricultural University). Three quarters of the phosphorus goes in before planting.',
                'ar' => 'إجمالي الموسم 200-150-100 كجم/هكتار N-P2O5-K2O (جامعة تاميل نادو الزراعية). ثلاثة أرباع الفوسفور قبل الزراعة.',
            ]),
            'chili' => $this->fruitVegetable($code, 120, 80, 80, [
                'en' => 'Season total 120-80-80 kg/ha N-P2O5-K2O (Tamil Nadu Agricultural University). Another page of the same university gives about 200-62.5-250 through drip, so check this one first.',
                'ar' => 'إجمالي الموسم 120-80-80 كجم/هكتار N-P2O5-K2O (جامعة تاميل نادو الزراعية). صفحة أخرى للجامعة نفسها تذكر نحو 200-62.5-250 مع التنقيط، فراجع هذه الخطة أولاً.',
            ]),
            'sweet_pepper' => $this->fruitVegetable($code, 135, 86, 90, [
                'en' => 'Season total 135-86-90 kg/ha N-P2O5-K2O, the middle of the FAO range (N 100-170, P 25-50, K 50-100, read as pure P and K). FAO gives no split by stage, so the tomato split is used.',
                'ar' => 'إجمالي الموسم 135-86-90 كجم/هكتار N-P2O5-K2O، وهو وسط نطاق الفاو (N 100-170 وP 25-50 وK 50-100 على أنها P وK نقية). لا تذكر الفاو توزيعاً على المراحل، فاستُخدم توزيع الطماطم.',
            ]),
            'cucumber' => ['lines' => [
                $this->perHectare('0', 'n', 60), $this->perHectare('0', 'p', 100), $this->perHectare('0', 'k', 100),
                ...$this->weekly($code, ['2' => .2, '6' => .4, '8' => .4], 40, 100),
            ], 'notes' => [
                'en' => 'Season total 100-100-200 kg/ha N-P2O5-K2O for 30 to 40 t/ha, with 60 kg of nitrogen before planting (Haifa). The split of the rest over the stages is an estimate.',
                'ar' => 'إجمالي الموسم 100-100-200 كجم/هكتار N-P2O5-K2O لإنتاج 30 إلى 40 طن/هكتار، منها 60 كجم نيتروجين قبل الزراعة (هايفا). توزيع الباقي على المراحل تقديري.',
            ]],
            'zucchini' => ['lines' => [
                $this->perHectare('0', 'n', 84), $this->perHectare('0', 'p', 134), $this->perHectare('0', 'k', 67),
                ...$this->weekly($code, ['1' => .3, '6' => .3, '8' => .4], 84, 67),
            ], 'notes' => [
                'en' => 'Season total 168-134-134 kg/ha N-P2O5-K2O (University of Florida, phosphorus and potassium only when a soil test is very low). Half the nitrogen and potassium goes in before planting; the split of the rest over the stages is an estimate.',
                'ar' => 'إجمالي الموسم 168-134-134 كجم/هكتار N-P2O5-K2O (جامعة فلوريدا، والفوسفور والبوتاسيوم فقط إذا كان تحليل التربة منخفضاً جداً). نصف النيتروجين والبوتاسيوم قبل الزراعة، وتوزيع الباقي على المراحل تقديري.',
            ]],
            'potato' => ['lines' => [
                $this->perHectare('0', 'n', 60), $this->perHectare('0', 'p', 120), $this->perHectare('0', 'k', 60),
                ...array_map(fn (string $n, int $kg) => $this->perHectare('2', $n, $kg, timing: ['en' => 'About 30 days after planting, when earthing up', 'ar' => 'بعد نحو 30 يوماً من الزراعة، مع التحضين']), ['n', 'p', 'k'], [60, 120, 60]),
            ], 'notes' => [
                'en' => 'Season total 120-240-120 kg/ha N-P2O5-K2O: half before planting, half at 30 days (Tamil Nadu Agricultural University).',
                'ar' => 'إجمالي الموسم 120-240-120 كجم/هكتار N-P2O5-K2O: النصف قبل الزراعة والنصف بعد 30 يوماً (جامعة تاميل نادو الزراعية).',
            ]],
            'onion' => ['lines' => [
                $this->perHectare('0', 'n', 50), $this->perHectare('0', 'p', 150), $this->perHectare('0', 'k', 75),
                $this->perHectare('1', 'n', 50, timing: ['en' => 'About 30 days after planting', 'ar' => 'بعد نحو 30 يوماً من الزراعة']),
            ], 'notes' => [
                'en' => '50-150-75 kg/ha N-P2O5-K2O before planting and 50 kg of nitrogen at 30 days (Tamil Nadu Agricultural University).',
                'ar' => '50-150-75 كجم/هكتار N-P2O5-K2O قبل الزراعة و50 كجم نيتروجين بعد 30 يوماً (جامعة تاميل نادو الزراعية).',
            ]],
            'carrot' => ['lines' => [
                $this->perHectare('0', 'manure', 30000, timing: ['en' => 'Before sowing', 'ar' => 'قبل البذر']),
                $this->perHectare('0', 'n', 90), $this->perHectare('0', 'p', 90), $this->perHectare('0', 'k', 90),
                $this->perHectare('4', 'n', 45), $this->perHectare('4', 'p', 45), $this->perHectare('4', 'k', 45),
            ], 'notes' => [
                'en' => '30 t/ha manure and 90-90-90 kg/ha N-P2O5-K2O at sowing, then 45-45-45 at 45 days (Tamil Nadu Agricultural University).',
                'ar' => '30 طن/هكتار سماد بلدي و90-90-90 كجم/هكتار N-P2O5-K2O عند البذر، ثم 45-45-45 بعد 45 يوماً (جامعة تاميل نادو الزراعية).',
            ]],
            default => null,
        };
    }

    private function mango(): array
    {
        $lines = [];
        // Grams of N, P2O5 and K2O per tree and year, in two halves after harvest.
        foreach ([[1, 1, 100, 50, 100], [2, 2, 200, 100, 200], [3, 3, 300, 200, 300], [4, 4, 400, 300, 400], [5, 5, 500, 400, 500],
            [6, 6, 600, 500, 600], [7, 9, 700, 500, 700], [10, null, 1000, 500, 1000]] as [$from, $to, $n, $p, $k]) {
            foreach (['n' => $n, 'p' => $p, 'k' => $k] as $nutrient => $grams) {
                $lines[] = $this->perTree('9', $nutrient, $grams / 2, 90, $from, $to);
            }
        }

        return ['lines' => $lines, 'notes' => [
            'en' => 'Grams of nutrient per tree by age, in two halves after harvest (National Horticulture Board, India). The guide also gives manure: 5 kg per tree in year 1, rising to 50 kg from year 10. Years 8 and 9 use the amount for year 7.',
            'ar' => 'جرامات العناصر لكل شجرة حسب العمر، على نصفين بعد الحصاد (المجلس الوطني للبستنة، الهند). ويذكر الدليل أيضاً السماد البلدي: 5 كجم للشجرة في السنة الأولى حتى 50 كجم من السنة العاشرة. السنتان 8 و9 تأخذان كمية السنة 7.',
        ]];
    }

    private function banana(): array
    {
        return ['lines' => [
            $this->perTree('1', 'p', 30),
            $this->perTree('1', 'n', 200 * .8 / $this->rounds('banana', '1', 7), 7), $this->perTree('1', 'k', 300 * .6 / $this->rounds('banana', '1', 7), 7),
            $this->perTree('5', 'n', 200 * .2 / $this->rounds('banana', '5', 7), 7), $this->perTree('5', 'k', 300 * .32 / $this->rounds('banana', '5', 7), 7),
            $this->perTree('7', 'k', 300 * .08 / $this->rounds('banana', '7', 7), 7),
        ], 'notes' => [
            'en' => '200-30-300 g N-P2O5-K2O per plant and crop, given weekly with the water (Tamil Nadu Agricultural University). "Per tree" is per mat.',
            'ar' => '200-30-300 جم N-P2O5-K2O لكل نبتة في الدورة، أسبوعياً مع مياه الري (جامعة تاميل نادو الزراعية). "لكل شجرة" تعني لكل جورة.',
        ]];
    }

    /** @param int $perHectare kg of N (and as much K2O) a year for trees in year 4 or later */
    private function citrus(int $perHectare): array
    {
        $lines = [];
        // Two thirds in the first half of the year, one third in September and October.
        foreach ([[1, 1, 102], [2, 2, 204], [3, 3, 306]] as [$from, $to, $grams]) {
            foreach (['1', '7', '8'] as $stage) {
                foreach (['n', 'k'] as $nutrient) {
                    $lines[] = $this->perTree($stage, $nutrient, $grams / 3, null, $from, $to);
                }
            }
        }
        foreach (['1', '7', '8'] as $stage) {
            foreach (['n', 'k'] as $nutrient) {
                $lines[] = [...$this->perHectare($stage, $nutrient, $perHectare / 3), 'age_from' => 4];
            }
        }

        return ['lines' => $lines, 'notes' => [
            'en' => 'Middle of the University of Florida ranges: 102, 204 and 306 g of nitrogen per tree in years 1 to 3, then '.$perHectare.' kg/ha, with as much potassium (K2O). Two thirds in the first half of the year, one third in September and October. Give phosphorus only when a soil or leaf test asks for it.',
            'ar' => 'وسط نطاقات جامعة فلوريدا: 102 و204 و306 جم نيتروجين للشجرة في السنوات 1 إلى 3، ثم '.$perHectare.' كجم/هكتار، ومثلها بوتاسيوم (K2O). الثلثان في النصف الأول من السنة والثلث في سبتمبر وأكتوبر. يُعطى الفوسفور فقط إذا طلبه تحليل تربة أو أوراق.',
        ]];
    }

    private function datePalm(): array
    {
        $lines = [];
        foreach ([[1, 3, 262], [4, null, 525]] as [$from, $to, $grams]) {
            $rounds = array_sum(array_map(fn (string $stage) => $this->rounds('date_palm', $stage, 30), ['1', '7', '8']));
            foreach (['1', '7', '8'] as $stage) {
                $lines[] = $this->perTree($stage, 'n', $grams / $rounds, 30, $from, $to);
            }
        }

        return ['lines' => [...$lines, $this->perTree(null, 'p', 138 / 4, 90), $this->perTree(null, 'k', 540 / 4, 90)], 'notes' => [
            'en' => 'Per palm and year (FAO): 262 g of nitrogen up to year 3 and 525 g from year 4, monthly from the season start to ripening; 138 g P2O5 and 540 g K2O every three months. The guide\'s own product table gives other totals, so check these first.',
            'ar' => 'لكل نخلة في السنة (الفاو): 262 جم نيتروجين حتى السنة 3 و525 جم من السنة 4، شهرياً من بداية الموسم حتى النضج، و138 جم P2O5 و540 جم K2O كل ثلاثة أشهر. جدول المنتجات في الدليل نفسه يعطي مجاميع أخرى، فراجع هذه أولاً.',
        ]];
    }

    private function grape(): array
    {
        $lines = [];
        foreach (['0' => [12, 18, 24, null], '6' => [30, 21, 48, 7], '7' => [36, 15, 72, 7], '8' => [6, 6, 48, 14], '9' => [36, 0, 48, null]] as $stage => [$n, $p, $k, $every]) {
            $stage = (string) $stage;
            $rounds = $every ? $this->rounds('grape', $stage, $every) : 1;
            if ($p > 0) {
                $lines[] = [...$this->perHectare($stage, 'p', $p), 'age_from' => 3];
            }
            foreach (['n' => $n, 'k' => $k] as $nutrient => $kg) {
                $lines[] = [...$this->perHectare($stage, $nutrient, $kg / $rounds, $every), 'age_from' => 3];
            }
        }

        return ['lines' => $lines, 'notes' => [
            'en' => 'For bearing vines at 30 t/ha: 120-60-240 kg/ha N-P2O5-K2O split over the stages (Haifa), inside the FAO range. Lower it for a smaller crop. No amounts were found for vines in years 1 and 2.',
            'ar' => 'للكروم المثمرة بإنتاج 30 طن/هكتار: 120-60-240 كجم/هكتار N-P2O5-K2O موزعة على المراحل (هايفا)، ضمن نطاق الفاو. قللها لإنتاج أقل. لم توجد كميات للكروم في السنتين 1 و2.',
        ]];
    }

    private function pomegranate(): array
    {
        $lines = [];
        foreach ([[2, 2, 250, 125, 125], [3, 5, 500, 125, 250], [6, null, 625, 250, 250]] as [$from, $to, $n, $p, $k]) {
            foreach (['n' => $n / 2, 'p' => $p, 'k' => $k] as $nutrient => $grams) {
                $lines[] = $this->perTree('0', $nutrient, $grams, null, $from, $to);
            }
            $lines[] = $this->perTree('7', 'n', $n / 2 / $this->rounds('pomegranate', '7', 30), 30, $from, $to);
        }

        return ['lines' => $lines, 'notes' => [
            'en' => 'Per tree and year (National Horticulture Board, India): half the nitrogen and all the phosphorus and potassium at the start of the season, the rest of the nitrogen monthly while the fruit grows. The guide also gives manure: 5 kg rising to 40 kg per tree. No amounts were found for year 1.',
            'ar' => 'لكل شجرة في السنة (المجلس الوطني للبستنة، الهند): نصف النيتروجين وكل الفوسفور والبوتاسيوم في بداية الموسم، وباقي النيتروجين شهرياً أثناء نمو الثمار. ويذكر الدليل أيضاً السماد البلدي: من 5 إلى 40 كجم للشجرة. لم توجد كميات للسنة الأولى.',
        ]];
    }

    private function coffee(): array
    {
        return ['lines' => [
            $this->perTree('7', 'npk', 30, null, 1, 1), $this->perTree('7', 'npk', 30, 90, 2, 2), $this->perTree('7', 'npk', 60, 90, 3, 3),
            $this->perTree('7', 'npk', 90, 90, 4, 4), $this->perTree('7', 'npk', 120, 90, 5),
        ], 'notes' => [
            'en' => 'NPK 15-15-15 per tree (FAO): 30 g once in year 1, then three times a year 30 g, 60 g, 90 g and, from year 5, 120 g. Or manure instead: 0.7 to 2.5 kg per tree.',
            'ar' => 'سماد مركب 15-15-15 لكل شجرة (الفاو): 30 جم مرة واحدة في السنة 1، ثم ثلاث مرات في السنة 30 جم و60 جم و90 جم، ومن السنة 5 120 جم. أو سماد بلدي بدلاً منه: 0.7 إلى 2.5 كجم للشجرة.',
        ]];
    }

    /**
     * Phosphorus three quarters before planting; nitrogen and potassium weekly with the water.
     *
     * @param  array{en: string, ar: string}  $notes
     */
    private function fruitVegetable(string $code, float $n, float $p, float $k, array $notes): array
    {
        return ['lines' => [
            $this->perHectare('0', 'p', $p * .75, timing: ['en' => 'Before planting', 'ar' => 'قبل الزراعة']),
            $this->perHectare('2', 'p', $p * .25),
            ...$this->weekly($code, ['1' => .25, '2' => .25, '6' => .3, '8' => .2], $n, $k),
        ], 'notes' => $notes];
    }

    /**
     * @param  array<string, float>  $shares  stage => part of the total
     * @return list<array<string, mixed>>
     */
    private function weekly(string $code, array $shares, float $n, float $k): array
    {
        $lines = [];
        foreach ($shares as $stage => $share) {
            $rounds = $this->rounds($code, (string) $stage, 7);
            $lines[] = $this->perHectare((string) $stage, 'n', $n * $share / $rounds, 7);
            $lines[] = $this->perHectare((string) $stage, 'k', $k * $share / $rounds, 7);
        }

        return $lines;
    }

    /** How many times something given every so many days falls inside a stage of the calendar. */
    private function rounds(string $code, string $stage, int $days): int
    {
        [$from, $to] = CropCalendarSeeder::CALENDARS[$code][$stage];

        return intdiv($to - $from, $days) + 1;
    }

    /** @return array<string, mixed> grams of nutrient per tree, as fertilizer */
    private function perTree(?string $stage, string $nutrient, float $grams, ?int $every = null, ?int $from = null, ?int $to = null): array
    {
        [$en, $ar, $share] = self::PRODUCTS[$nutrient];

        return ['stage' => $stage, 'product' => ['en' => $en, 'ar' => $ar], 'method' => $this->method($nutrient, $every), 'quantity' => round($grams / $share),
            'unit' => 'g', 'basis' => 'per_tree', 'every_days' => $every, 'age_from' => $from, 'age_to' => $to];
    }

    /**
     * @param  array{en: string, ar: string}|null  $timing
     * @return array<string, mixed> kilograms of nutrient per hectare, as fertilizer
     */
    private function perHectare(?string $stage, string $nutrient, float $kilograms, ?int $every = null, ?array $timing = null): array
    {
        [$en, $ar, $share] = self::PRODUCTS[$nutrient];

        return ['stage' => $stage, 'product' => ['en' => $en, 'ar' => $ar], 'method' => $this->method($nutrient, $every), 'quantity' => round($kilograms / $share, 1),
            'unit' => 'kg', 'basis' => 'per_hectare', 'every_days' => $every, ...($timing ? ['timing' => $timing] : [])];
    }

    /** What is given every week or two goes with the water. */
    private function method(string $nutrient, ?int $every): string
    {
        return $every !== null && $every <= 14 && in_array($nutrient, ['n', 'k'], true) ? 'fertigation' : 'soil';
    }

    /** @return array{notes: array{en: string, ar: string}, lines: list<array<string, mixed>>} */
    private function watering(string $code): array
    {
        $lines = match ($code) {
            // About 25 litres a day.
            'banana' => [$this->perPlant(2, 50)],
            // Litres a day by age, averaged over the year.
            'pomegranate' => [$this->perPlant(7, 15, 1, 1), $this->perPlant(7, 57, 2, 2), $this->perPlant(7, 160, 3, 3), $this->perPlant(7, 228, 4, 4), $this->perPlant(7, 297, 5)],
            'qat' => [$this->perArea('0', 14, 25), $this->perArea('1', 14, 25), $this->perArea('3', 14, 30), $this->perArea('4', 14, 35), $this->perArea('9', 28, 35), $this->perArea(null, 21, 40)],
            'mango' => [$this->perPlant(3, 43, 1, 2), $this->perPlant(5, null, 3, 5), ...$this->grown($code)],
            'orange' => [$this->perPlant(5, 35, 1, 2), $this->perPlant(7, 134, 3, 5), ...$this->grown($code)],
            'tangerine' => [$this->perPlant(5, 32, 1, 2), $this->perPlant(7, 121, 3, 5), ...$this->grown($code)],
            'coffee' => [$this->perPlant(3, 26, 1, 1), $this->perPlant(3, 32, 2, 2), $this->perPlant(3, 42, 3, 3), ...$this->grown($code)],
            'date_palm' => [$this->perPlant(3, null, 1, 3), ...$this->grown($code)],
            'grape' => [$this->perPlant(3, null, 1, 2), ...$this->grown($code)],
            default => $this->vegetable($code),
        };

        $extra = match ($code) {
            'banana' => ['en' => 'About 25 litres a day per mat (Tamil Nadu Agricultural University). Give less to new plants and in cool months.', 'ar' => 'نحو 25 لتراً في اليوم لكل جورة (جامعة تاميل نادو الزراعية). قلل للنباتات الجديدة وفي الأشهر الباردة.'],
            'pomegranate' => ['en' => 'Litres per tree by age, the yearly average of figures from Maharashtra, India (Bangar and Kadam 2000). Summer needs were about one and a half times the average. Uneven watering between flowering and ripening makes fruit drop and crack.', 'ar' => 'لترات لكل شجرة حسب العمر، وهي المتوسط السنوي لأرقام من ماهاراشترا في الهند (Bangar وKadam 2000). الحاجة في الصيف نحو مرة ونصف من المتوسط. عدم انتظام الري بين الإزهار والنضج يسقط الثمار ويشققها.'],
            'qat' => ['en' => 'From the water irrigated qat used in the Yemen highlands: 603 to 787 mm a year, at most 2.5 mm a day. How often to water is an estimate. No published fertilizer rate was found for qat, so there is no fertilizer plan.', 'ar' => 'من استهلاك القات المروي في المرتفعات اليمنية: 603 إلى 787 ملم في السنة، و2.5 ملم في اليوم على الأكثر. عدد أيام الري تقديري. لم يوجد معدل تسميد منشور للقات، لذلك لا توجد خطة تسميد.'],
            'mango' => ['en' => 'Young trees: up to 100 litres a week in the first two years (Northern Territory, Australia), every 4 to 5 days until year 5 (National Horticulture Board, India; no amount found). Water rarely in the 2 to 3 months before flowering.', 'ar' => 'الأشجار الصغيرة: حتى 100 لتر في الأسبوع في أول سنتين (الإقليم الشمالي، أستراليا)، وكل 4 إلى 5 أيام حتى السنة 5 (المجلس الوطني للبستنة، الهند، بلا كمية). قلل الري في الشهرين إلى الثلاثة قبل الإزهار.'],
            'orange', 'tangerine' => ['en' => 'Young trees from the University of Arizona table for trees with a canopy of about 1.2 m, then 2.4 m; the ages are an estimate. In July trees there used almost twice this amount.', 'ar' => 'الأشجار الصغيرة من جدول جامعة أريزونا لأشجار عرض تاجها نحو 1.2 م ثم 2.4 م، والأعمار تقديرية. في يوليو تستهلك الأشجار هناك نحو ضعف هذه الكمية.'],
            'coffee' => ['en' => 'Young trees from the Netafim coffee guide, averaged over the year. A dry spell of some weeks before flowering helps coffee flower together.', 'ar' => 'الأشجار الصغيرة من دليل نتافيم للبن، بمتوسط السنة. فترة جفاف لبضعة أسابيع قبل الإزهار تساعد البن على الإزهار دفعة واحدة.'],
            'date_palm' => ['en' => 'Growers surveyed in Hadramout watered every 30 to 40 days. No amount was found for palms in years 1 to 3.', 'ar' => 'المزارعون في مسح حضرموت يروون كل 30 إلى 40 يوماً. لم توجد كمية للنخيل في السنوات 1 إلى 3.'],
            'grape' => ['en' => 'Vines in Bani Hushaish needed 601 mm a year with bubblers and 736 mm with basins, most in May and June. No amount was found for vines in years 1 and 2.', 'ar' => 'احتاجت الكروم في بني حشيش 601 ملم في السنة مع الفقاعات و736 ملم مع الأحواض، وأكثرها في مايو ويونيو. لم توجد كمية للكروم في السنتين 1 و2.'],
            'onion' => ['en' => 'Stop watering 7 to 15 days before harvest.', 'ar' => 'أوقف الري قبل الحصاد بـ 7 إلى 15 يوماً.'],
            'tomato' => ['en' => 'A tomato season in Abyan used 626 mm.', 'ar' => 'استهلك موسم الطماطم في أبين 626 ملم.'],
            'sweet_pepper', 'chili' => ['en' => 'FAO advises watering peppers every 4 to 7 days, 600 to 900 mm a season.', 'ar' => 'تنصح الفاو بري الفلفل كل 4 إلى 7 أيام، و600 إلى 900 ملم في الموسم.'],
            default => null,
        };
        $computed = ! in_array($code, ['banana', 'pomegranate', 'qat'], true);

        return ['lines' => $lines, 'notes' => array_map(fn (string $locale) => implode("\n", array_filter([$extra[$locale] ?? null, $computed ? self::WATER_SOURCE[$locale] : null])), ['en' => 'en', 'ar' => 'ar'])];
    }

    /** @return list<array<string, mixed>> a line for each stage, for trees whose canopy has filled its space */
    private function grown(string $code): array
    {
        [$from, $days, $rest] = self::TREES[$code];
        $lines = [];
        foreach (array_keys(CropCalendarSeeder::CALENDARS[$code]) as $stage) {
            $stage = (string) $stage;
            // Mango waits for flowers, and trees at rest need less.
            $every = $stage === '9' || ($code === 'mango' && in_array($stage, ['1', '3'], true)) ? $rest : $days;
            $lines[] = [...$this->perArea($stage, $every, $this->use($code, $stage) * $days), 'age_from' => $from];
        }

        // On a farm without a season the calendar expects no stage.
        return [...$lines, [...$this->perArea(null, $days, $this->use($code, '6') * $days), 'age_from' => $from]];
    }

    /** @return list<array<string, mixed>> */
    private function vegetable(string $code): array
    {
        $days = self::VEGETABLES[$code];

        return array_map(fn (int|string $stage) => $this->perArea((string) $stage, $days, $this->use($code, (string) $stage) * $days), array_keys(CropCalendarSeeder::CALENDARS[$code]));
    }

    /** Millimetres a day at a stage. */
    private function use(string $code, string $stage): float
    {
        $kc = CropWeatherDefaults::for($code);
        // Annual crops grow into their full use between the early stages and flowering.
        if (isset(self::VEGETABLES[$code]) && in_array($stage, ['2', '3'], true)) {
            return ($kc['kc_ini'] + $kc['kc_mid']) / 2 * self::ET0_MM;
        }

        return $kc[CropWeatherDefaults::kcKey($stage)] * self::ET0_MM;
    }

    /** @return array<string, mixed> */
    private function perArea(?string $stage, int $days, float $millimetres): array
    {
        return ['stage' => $stage, 'method' => 'drip', 'every_days' => $days, 'litres_per_m2' => round($millimetres, 1)];
    }

    /** @return array<string, mixed> */
    private function perPlant(int $days, ?float $litres, ?int $from = null, ?int $to = null): array
    {
        return ['method' => 'drip', 'every_days' => $days, 'litres_per_tree' => $litres, 'age_from' => $from, 'age_to' => $to];
    }
}
