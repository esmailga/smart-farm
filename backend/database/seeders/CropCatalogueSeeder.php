<?php

namespace Database\Seeders;

use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Catalogue\Models\Rootstock;
use Illuminate\Database\Seeder;

/**
 * Global launch catalogue: 7 fruits, 9 vegetables, coffee and qat, with common
 * varieties grown in Yemen, rootstocks and BBCH principal growth stages.
 *
 * Varieties are a starting list for review by the platform admin. Re-seeding
 * only adds what is missing and never changes an item an admin has edited.
 */
class CropCatalogueSeeder extends Seeder
{
    /** BBCH principal growth stages: code => [en, ar]. */
    private const STAGES = [
        '0' => ['Germination / bud development', 'الإنبات / تطور البراعم'],
        '1' => ['Leaf development', 'تطور الأوراق'],
        '2' => ['Formation of side shoots', 'تكوين الفروع الجانبية'],
        '3' => ['Shoot development / stem elongation', 'نمو الأفرع واستطالة الساق'],
        '4' => ['Development of harvestable vegetative parts', 'تكوّن الأجزاء الخضرية المحصودة'],
        '5' => ['Inflorescence emergence', 'ظهور النورات'],
        '6' => ['Flowering', 'الإزهار'],
        '7' => ['Fruit development', 'تطور الثمار'],
        '8' => ['Ripening / maturity', 'النضج'],
        '9' => ['Senescence / start of dormancy', 'الشيخوخة / بداية السكون'],
    ];

    /** Crop-specific wording that replaces the general stage name: code => [stage => [en, ar]]. */
    private const STAGE_NAMES = [
        'potato' => ['0' => ['Sprouting', 'التزريع'], '4' => ['Tuber formation', 'تكوّن الدرنات']],
        'onion' => ['4' => ['Bulb development', 'تكوّن الأبصال'], '9' => ['Leaves fall over (bulb ripe)', 'رقاد الأوراق (نضج البصلة)']],
        'carrot' => ['4' => ['Root development', 'تكوّن الجذور'], '9' => ['Roots full size (ready to lift)', 'اكتمال حجم الجذور (جاهزة للقلع)']],
        'qat' => ['4' => ['Shoots ready for cutting', 'الأفرع جاهزة للقطف']],
        'banana' => ['0' => ['Sucker development', 'نمو الخلفات'], '5' => ['Bunch emergence (shooting)', 'ظهور العذق (الطلوع)']],
        'date_palm' => ['5' => ['Spathe emergence', 'ظهور الطلع'], '7' => ['Fruit development (Hababouk, Kimri)', 'تطور الثمار (حبابوك، كمري)'], '8' => ['Ripening (Khalal / Bisr, Rutab, Tamr)', 'النضج (خلال / بسر، رطب، تمر)']],
        'coffee' => ['8' => ['Cherry ripening', 'نضج الكرز']],
    ];

    /** Crops that grow in mats, with the stems growers keep on one mat (mother, daughter, granddaughter, follower). */
    private const MAT_CROPS = ['banana' => 4];

    private const PERENNIAL_FRUIT_STAGES = ['0', '1', '3', '5', '6', '7', '8', '9'];

    private const FRUIT_VEGETABLE_STAGES = ['0', '1', '2', '5', '6', '7', '8', '9'];

    /**
     * code => [en, ar, scientific name, category, lifecycle, harvest part, stages, varieties, rootstocks]
     * varieties / rootstocks: code => [en, ar]
     */
    private const CROPS = [
        'mango' => ['Mango', 'مانجو', 'Mangifera indica', 'fruit', 'perennial', 'fruit', self::PERENNIAL_FRUIT_STAGES, [
            'taimour' => ['Taimour', 'تيمور'],
            'qalb_al_thor' => ['Qalb al-Thor', 'قلب الثور'],
            'sudani' => ['Sudani', 'سوداني'],
            'keitt' => ['Keitt', 'كيت'],
            'tommy_atkins' => ['Tommy Atkins', 'تومي أتكنز'],
            'kent' => ['Kent', 'كنت'],
        ], [
            'local_seedling' => ['Local seedling', 'أصل بذري بلدي'],
        ]],
        'banana' => ['Banana', 'موز', 'Musa spp.', 'fruit', 'perennial', 'fruit', ['0', '1', '5', '7', '8', '9'], [
            'dwarf_cavendish' => ['Dwarf Cavendish', 'كافنديش القزم'],
            'grand_naine' => ['Grand Naine', 'جراند نان'],
            'williams' => ['Williams', 'وليامز'],
        ], []],
        'orange' => ['Orange', 'برتقال', 'Citrus sinensis', 'fruit', 'perennial', 'fruit', self::PERENNIAL_FRUIT_STAGES, [
            'baladi' => ['Baladi (local)', 'بلدي'],
            'valencia' => ['Valencia', 'فالنسيا'],
            'washington_navel' => ['Washington Navel', 'أبو سرة (واشنطن)'],
        ], [
            'sour_orange' => ['Sour orange', 'النارنج'],
            'volkamer_lemon' => ['Volkamer lemon', 'ليمون فولكامريانا'],
            'carrizo_citrange' => ['Carrizo citrange', 'سيترانج كاريزو'],
        ]],
        'tangerine' => ['Tangerine', 'يوسفي', 'Citrus reticulata', 'fruit', 'perennial', 'fruit', self::PERENNIAL_FRUIT_STAGES, [
            'baladi' => ['Baladi (local)', 'بلدي'],
            'murcott' => ['Murcott', 'موركت'],
            'clementine' => ['Clementine', 'كليمنتين'],
        ], [
            'sour_orange' => ['Sour orange', 'النارنج'],
            'volkamer_lemon' => ['Volkamer lemon', 'ليمون فولكامريانا'],
            'carrizo_citrange' => ['Carrizo citrange', 'سيترانج كاريزو'],
        ]],
        'date_palm' => ['Date palm', 'نخيل التمر', 'Phoenix dactylifera', 'fruit', 'perennial', 'fruit', ['1', '5', '6', '7', '8'], [
            'majraf' => ['Majraf', 'مجراف'],
            'barhi' => ['Barhi', 'برحي'],
            'khalas' => ['Khalas', 'خلاص'],
            'sukari' => ['Sukari', 'سكري'],
            'medjool' => ['Medjool', 'مجهول'],
        ], []],
        'grape' => ['Grape', 'عنب', 'Vitis vinifera', 'fruit', 'perennial', 'fruit', self::PERENNIAL_FRUIT_STAGES, [
            'raziqi' => ['Raziqi', 'رازقي'],
            'asimi' => ['Asimi', 'عاصمي'],
            'bayadh' => ['Bayadh', 'بياض'],
            'aswad' => ['Aswad (black)', 'أسود'],
        ], [
            'own_roots' => ['Own roots', 'على جذوره'],
            'paulsen_1103' => ['1103 Paulsen', 'بولسن 1103'],
            'ramsey' => ['Ramsey', 'رامزي'],
        ]],
        'pomegranate' => ['Pomegranate', 'رمان', 'Punica granatum', 'fruit', 'perennial', 'fruit', self::PERENNIAL_FRUIT_STAGES, [
            'baladi' => ['Baladi (local)', 'بلدي'],
            'taifi' => ['Taifi', 'طائفي'],
            'wonderful' => ['Wonderful', 'وندرفل'],
        ], []],
        'coffee' => ['Coffee (Arabica)', 'بن عربي', 'Coffea arabica', 'cash_crop', 'perennial', 'fruit', self::PERENNIAL_FRUIT_STAGES, [
            'udaini' => ['Udaini', 'عديني'],
            'dawairi' => ['Dawairi', 'دوائري'],
            'tufahi' => ['Tufahi', 'تفاحي'],
            'jaadi' => ['Jaadi', 'جعدي'],
        ], []],
        'qat' => ['Qat', 'قات', 'Catha edulis', 'cash_crop', 'perennial', 'leaf', ['0', '1', '3', '4', '6', '9'], [
            'arhabi' => ['Arhabi', 'أرحبي'],
            'hamdani' => ['Hamdani', 'همداني'],
            'sabri' => ['Sabri', 'صبري'],
            'dhulai' => ["Dhula'i", 'ضلاعي'],
            // Yemeni qat "varieties" are mostly names of origin used as market grades.
            'shami' => ['Shami', 'شامي'],
            'matari' => ['Matari', 'مطري'],
            'rujami' => ['Rujami', 'رجامي'],
            'mawi' => ['Mawi', 'ماوي'],
            'harazi' => ['Harazi', 'حرازي'],
            'haimi' => ['Haimi', 'حيمي'],
            'sadi' => ["Sa'di", 'صعدي'],
            'ibbi' => ['Ibbi', 'إبي'],
            'basi' => ["Ba'si", 'بعسي'],
            'yafii' => ["Yafi'i", 'يافعي'],
            'jaashni' => ["Ja'ashni", 'جعشني'],
            'sharabi' => ["Shar'abi", 'شرعبي'],
        ], []],
        'tomato' => ['Tomato', 'طماطم', 'Solanum lycopersicum', 'vegetable', 'annual', 'fruit', self::FRUIT_VEGETABLE_STAGES, [
            'baladi' => ['Baladi (local)', 'بلدي'],
            'super_marmande' => ['Super Marmande', 'سوبر مارمند'],
            'money_maker' => ['Money Maker', 'موني ميكر'],
            'castle_rock' => ['Castle Rock', 'كاسل روك'],
        ], []],
        'potato' => ['Potato', 'بطاطس', 'Solanum tuberosum', 'vegetable', 'annual', 'tuber', ['0', '1', '2', '3', '4', '6', '9'], [
            'spunta' => ['Spunta', 'سبونتا'],
            'diamant' => ['Diamant', 'ديامونت'],
        ], []],
        'onion' => ['Onion', 'بصل', 'Allium cepa', 'vegetable', 'annual', 'bulb', ['0', '1', '4', '9'], [
            'bombay_red' => ['Bombay Red', 'بومباي الأحمر'],
            'texas_early_grano' => ['Texas Early Grano', 'تكساس إيرلي جرانو'],
            'red_creole' => ['Red Creole', 'ريد كريول'],
        ], []],
        'cucumber' => ['Cucumber', 'خيار', 'Cucumis sativus', 'vegetable', 'annual', 'fruit', self::FRUIT_VEGETABLE_STAGES, [
            'beit_alpha' => ['Beit Alpha', 'بيت ألفا'],
            'baladi' => ['Baladi (local)', 'بلدي'],
        ], []],
        'sweet_pepper' => ['Sweet pepper', 'فلفل حلو', 'Capsicum annuum', 'vegetable', 'annual', 'fruit', self::FRUIT_VEGETABLE_STAGES, [
            'california_wonder' => ['California Wonder', 'كاليفورنيا وندر'],
            'yolo_wonder' => ['Yolo Wonder', 'يولو وندر'],
        ], []],
        'zucchini' => ['Zucchini', 'كوسة', 'Cucurbita pepo', 'vegetable', 'annual', 'fruit', ['0', '1', '5', '6', '7', '8', '9'], [
            'baladi' => ['Baladi (local)', 'بلدي'],
            'eskandarani' => ['Eskandarani', 'إسكندراني'],
            'black_beauty' => ['Black Beauty', 'بلاك بيوتي'],
        ], []],
        'chili' => ['Chili pepper', 'فلفل حار', 'Capsicum annuum', 'vegetable', 'annual', 'fruit', self::FRUIT_VEGETABLE_STAGES, [
            'baladi' => ['Baladi (local)', 'بلدي'],
            'long_red_cayenne' => ['Long Red Cayenne', 'كايين الأحمر الطويل'],
            'jalapeno' => ['Jalapeño', 'هالابينو'],
            'serrano' => ['Serrano', 'سيرانو'],
        ], []],
        'carrot' => ['Carrot', 'جزر', 'Daucus carota subsp. sativus', 'vegetable', 'annual', 'root', ['0', '1', '4', '9'], [
            'baladi' => ['Baladi (local)', 'بلدي'],
            'nantes' => ['Nantes', 'نانت'],
            'chantenay' => ['Chantenay', 'شانتيني'],
            'kuroda' => ['Kuroda', 'كورودا'],
        ], []],
        'eggplant' => ['Eggplant', 'باذنجان', 'Solanum melongena', 'vegetable', 'annual', 'fruit', self::FRUIT_VEGETABLE_STAGES, [
            'baladi' => ['Baladi (local)', 'بلدي'],
            'black_beauty' => ['Black Beauty', 'بلاك بيوتي'],
            'long_purple' => ['Long Purple', 'البنفسجي الطويل'],
        ], []],
    ];

    public function run(): void
    {
        $sort = 0;
        foreach (self::CROPS as $code => [$en, $ar, $scientific, $category, $lifecycle, $part, $stages, $varieties, $rootstocks]) {
            $sort += 10;
            $crop = Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->first()
                ?? Crop::query()->create([
                    'code' => $code,
                    'name_translations' => ['en' => $en, 'ar' => $ar],
                    'scientific_name' => $scientific,
                    'category' => $category,
                    'lifecycle' => $lifecycle,
                    'harvest_part' => $part,
                    'max_stems' => self::MAT_CROPS[$code] ?? null,
                    'sort' => $sort,
                ]);

            $this->children(CropVariety::class, $crop, $varieties);
            $this->children(Rootstock::class, $crop, $rootstocks);

            foreach ($stages as $i => $stage) {
                [$stageEn, $stageAr] = self::STAGE_NAMES[$code][$stage] ?? self::STAGES[$stage];
                GrowthStage::query()->firstOrCreate(
                    ['crop_id' => $crop->id, 'bbch_code' => $stage],
                    ['name_translations' => ['en' => $stageEn, 'ar' => $stageAr], 'sort' => $i],
                );
            }
        }
    }

    /**
     * @param  class-string<CropVariety|Rootstock>  $model
     * @param  array<string, array{string, string}>  $items
     */
    private function children(string $model, Crop $crop, array $items): void
    {
        $sort = 0;
        foreach ($items as $code => [$en, $ar]) {
            $exists = $model::query()->withoutGlobalScopes()->whereNull('organization_id')
                ->where('crop_id', $crop->id)->where('code', $code)->exists();
            if (! $exists) {
                $model::query()->create([
                    'crop_id' => $crop->id,
                    'code' => $code,
                    'name_translations' => ['en' => $en, 'ar' => $ar],
                    'sort' => $sort,
                ]);
            }
            $sort++;
        }
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::CROPS);
    }
}
