<?php

namespace Database\Seeders;

use App\Domains\Catalogue\Models\Crop;
use App\Domains\Health\Models\HealthCondition;
use App\Domains\Health\Models\Symptom;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Starter health knowledge base for the launch crops: common diseases, pests, nutrient
 * deficiencies and disorders in Yemen and the region, with weighted symptoms and
 * treatment options.
 *
 * Every condition is marked "needs expert review": an agronomist checks it in the admin
 * panel before customers rely on it. Doses are given only where they are well
 * established and generic (sulfur, copper, mancozeb, oils, Bt...); other active
 * ingredients are listed without a dose, and the product label always wins.
 *
 * Re-seeding only adds what is missing and never changes an item an admin has edited.
 */
class HealthKnowledgeSeeder extends Seeder
{
    /** code => [part, en, ar] */
    private const SYMPTOMS = [
        'leaf_white_powder' => ['leaf', 'White powdery coating on leaves', 'طبقة بيضاء دقيقية على الأوراق'],
        'leaf_dark_spots' => ['leaf', 'Dark brown or black spots on leaves', 'بقع بنية داكنة أو سوداء على الأوراق'],
        'leaf_concentric_rings' => ['leaf', 'Leaf spots with rings inside (like a target)', 'بقع على الأوراق بداخلها حلقات متداخلة (تشبه الهدف)'],
        'leaf_water_soaked' => ['leaf', 'Large water-soaked patches on leaves that turn brown fast', 'بقع مائية كبيرة على الأوراق تتحول بسرعة إلى البني'],
        'leaf_mould_underside' => ['leaf', 'Grey or white fuzzy growth under the leaves', 'نمو زغبي رمادي أو أبيض على السطح السفلي للأوراق'],
        'leaf_yellow_spots_upper' => ['leaf', 'Yellow, oily-looking spots on the upper leaf surface', 'بقع صفراء زيتية المظهر على السطح العلوي للورقة'],
        'leaf_orange_pustules' => ['leaf', 'Orange-yellow powdery spots under the leaves (rust)', 'بثرات مسحوقية برتقالية صفراء أسفل الأوراق (صدأ)'],
        'leaf_yellowing_old' => ['leaf', 'Older (lower) leaves turn yellow', 'اصفرار الأوراق القديمة (السفلى)'],
        'leaf_yellow_young_green_veins' => ['leaf', 'Young leaves yellow while their veins stay green', 'اصفرار الأوراق الحديثة مع بقاء العروق خضراء'],
        'leaf_yellow_between_veins_old' => ['leaf', 'Yellowing between the veins of older leaves', 'اصفرار ما بين العروق في الأوراق القديمة'],
        'leaf_edge_scorch' => ['leaf', 'Leaf edges brown and scorched', 'احتراق حواف الأوراق وتلونها بالبني'],
        'leaf_curl' => ['leaf', 'Leaves curled, cupped or crinkled', 'تجعد الأوراق والتفافها'],
        'leaf_mosaic' => ['leaf', 'Light and dark green mosaic pattern on leaves', 'تبرقش الأوراق بالأخضر الفاتح والداكن (موزاييك)'],
        'leaf_honeydew' => ['leaf', 'Sticky, shiny honeydew on leaves', 'مادة عسلية لامعة لزجة على الأوراق'],
        'leaf_sooty_mould' => ['leaf', 'Black sooty coating on leaves', 'طبقة سوداء سخامية على الأوراق'],
        'leaf_stippling' => ['leaf', 'Fine pale speckles all over the leaves', 'نقط باهتة دقيقة منتشرة على الأوراق'],
        'leaf_webbing' => ['leaf', 'Fine webbing on leaves and shoots', 'نسيج عنكبوتي دقيق على الأوراق والأفرع'],
        'leaf_mines' => ['leaf', 'Winding tunnels or blotches inside leaves', 'أنفاق متعرجة أو بقع شفافة داخل الأوراق'],
        'leaf_silvering' => ['leaf', 'Silvery streaks or scars on leaves', 'خطوط أو ندوب فضية على الأوراق'],
        'leaf_chewed' => ['leaf', 'Holes or chewed leaf edges', 'ثقوب في الأوراق أو حواف مأكولة'],
        'leaf_wilting' => ['leaf', 'Leaves wilt even when the soil is moist', 'ذبول الأوراق رغم رطوبة التربة'],
        'leaf_drop' => ['leaf', 'Early leaf drop', 'تساقط الأوراق قبل أوانها'],
        'leaf_insect_colonies' => ['leaf', 'Small soft insects clustered on young leaves or shoots', 'حشرات صغيرة رخوة متجمعة على الأوراق الحديثة أو الأفرع'],
        'leaf_whiteflies' => ['leaf', 'Tiny white insects fly up when leaves are moved', 'حشرات بيضاء صغيرة تطير عند تحريك الأوراق'],
        'leaf_streaks' => ['leaf', 'Yellow streaks along the leaf that turn brown or black', 'خطوط صفراء على طول الورقة تتحول إلى البني أو الأسود'],
        'leaf_scales' => ['leaf', 'Small shield-like insects stuck on leaves or twigs', 'حشرات صغيرة تشبه الدروع ملتصقة بالأوراق أو الأغصان'],
        'leaf_cottony_masses' => ['leaf', 'White cottony masses on leaves, stems or fruit', 'كتل قطنية بيضاء على الأوراق أو السيقان أو الثمار'],
        'leaf_bunched_top' => ['leaf', 'Narrow, upright leaves bunched at the top', 'أوراق ضيقة منتصبة متجمعة في القمة'],
        'leaf_small_pale' => ['leaf', 'New leaves small and pale', 'الأوراق الجديدة صغيرة وباهتة'],
        'shoot_dieback' => ['shoot', 'Twigs die back from the tip', 'جفاف الأفرع من القمة نحو الأسفل'],
        'shoot_malformed' => ['shoot', 'Malformed, bunched shoots or flower clusters', 'تشوّه الأفرع أو النورات الزهرية وتكتلها'],
        'crown_collapse' => ['shoot', 'Central leaves (heart) wilt or collapse', 'ذبول أوراق القلب (القمة النامية) أو انهيارها'],
        'flower_blackening' => ['flower', 'Flowers or flower clusters turn black', 'اسوداد الأزهار أو النورات'],
        'flower_drop' => ['flower', 'Flowers drop before fruit set', 'تساقط الأزهار قبل العقد'],
        'fruit_dark_sunken_spots' => ['fruit', 'Dark sunken spots on fruit', 'بقع داكنة غائرة على الثمار'],
        'fruit_soft_rot' => ['fruit', 'Soft, watery rot of fruit', 'تعفن طري مائي في الثمار'],
        'fruit_grey_mould' => ['fruit', 'Grey fuzzy mould on fruit or flowers', 'عفن رمادي زغبي على الثمار أو الأزهار'],
        'fruit_blossom_end_rot' => ['fruit', 'Dark leathery patch at the bottom (flower end) of fruit', 'بقعة داكنة جلدية في أسفل الثمرة (الطرف الزهري)'],
        'fruit_drop' => ['fruit', 'Young or ripening fruit drop early', 'تساقط الثمار الصغيرة أو الناضجة مبكرًا'],
        'fruit_cracking' => ['fruit', 'Cracked or split fruit', 'تشقق الثمار'],
        'fruit_larvae' => ['fruit', 'Holes in fruit or larvae inside', 'ثقوب في الثمار أو يرقات بداخلها'],
        'fruit_stings' => ['fruit', 'Small puncture marks on fruit with rot spreading around them', 'ثقوب لسع صغيرة على الثمار يحيط بها تعفن'],
        'fruit_sunburn' => ['fruit', 'Pale or brown patch on the sun-facing side of fruit', 'بقعة باهتة أو بنية على جانب الثمرة المعرض للشمس'],
        'fruit_scarring' => ['fruit', 'Scarred, rough or russeted fruit skin', 'ندوب وخشونة في قشرة الثمرة'],
        'fruit_tip_hole' => ['fruit', 'Small round hole at the tip of berries', 'ثقب دائري صغير في طرف الحبات'],
        'stem_canker' => ['stem', 'Sunken cankers on stems or branches', 'تقرحات غائرة على السيقان أو الأغصان'],
        'stem_brown_inside' => ['stem', 'Brown streaks inside the stem when cut', 'خطوط بنية داخل الساق عند قطعه'],
        'stem_base_rot' => ['stem', 'Rot at the stem base or crown', 'تعفن قاعدة الساق أو منطقة التاج'],
        'trunk_gum' => ['trunk', 'Gum oozing from the trunk or branches', 'إفراز صمغي من الجذع أو الأغصان'],
        'trunk_bark_cracking' => ['trunk', 'Bark cracks and peels near the trunk base', 'تشقق اللحاء وتقشره قرب قاعدة الجذع'],
        'trunk_bore_holes' => ['trunk', 'Holes in the trunk with chewed fibres, sawdust or oozing sap', 'ثقوب في الجذع مع ألياف ممضوغة أو نشارة أو إفرازات'],
        'root_galls' => ['root', 'Knots or swellings on roots', 'عقد أو انتفاخات على الجذور'],
        'root_rot' => ['root', 'Brown, soft, rotting roots', 'جذور بنية طرية متعفنة'],
        'root_forked' => ['root', 'Forked, twisted or misshapen harvested roots', 'جذور محصودة متفرعة أو ملتوية أو مشوهة'],
        'root_cracked' => ['root', 'Harvested roots split lengthwise', 'تشقق الجذور المحصودة طوليًا'],
        'tuber_rot' => ['root', 'Brown rot inside tubers or bulbs', 'تعفن بني داخل الدرنات أو الأبصال'],
        'plant_stunted' => ['whole_plant', 'Stunted, weak growth', 'تقزم النبات وضعف نموه'],
        'plant_collapse' => ['whole_plant', 'The whole plant wilts and collapses', 'ذبول النبات كاملًا وانهياره'],
    ];

    private const FRUIT_TREES = ['mango', 'orange', 'tangerine', 'pomegranate', 'grape'];

    private const WHITEFLY_VEGETABLES = ['tomato', 'cucumber', 'sweet_pepper', 'potato', 'zucchini', 'chili', 'eggplant'];

    /**
     * code => [type, en, ar, scientific, crops (empty = any), symptoms => weight,
     *          [favourable en, ar], [management en, ar], treatments]
     * treatment: [kind, en, ar, lines, notes en, notes ar]
     * line: [active ingredient, method, dose min, dose max, dose unit, repeats, interval days, phi days]
     */
    private static function conditions(): array
    {
        $sulfur = ['Sulfur (wettable powder)', 'spray', 2, 3, 'g_per_l', 3, 10, null];
        $copper = ['Copper oxychloride', 'spray', 2.5, 3, 'g_per_l', 3, 10, null];
        $mancozeb = ['Mancozeb', 'spray', 2, 2.5, 'g_per_l', 3, 7, null];
        $oil = ['Mineral (summer) oil', 'spray', 10, 15, 'ml_per_l', 2, 14, null];
        $neem = ['Neem oil (azadirachtin)', 'spray', 3, 5, 'ml_per_l', 3, 7, null];
        $bt = ['Bacillus thuringiensis', 'spray', 1, 2, 'g_per_l', 3, 7, 0];
        $label = fn (string $ingredient, string $method = 'spray') => [$ingredient, $method, null, null, null, null, null, null];

        $prune = fn (string $en, string $ar) => ['cultural', 'Sanitation and pruning', 'التقليم والنظافة', [], $en, $ar];

        return [
            'powdery_mildew' => ['fungal', 'Powdery mildew', 'البياض الدقيقي', 'Erysiphales (Erysiphe, Oidium, Podosphaera spp.)',
                ['mango', 'grape', 'pomegranate', 'cucumber', 'tomato', 'sweet_pepper', 'zucchini', 'chili', 'eggplant', 'carrot'],
                ['leaf_white_powder' => 5, 'leaf_curl' => 2, 'flower_blackening' => 2, 'flower_drop' => 2, 'fruit_scarring' => 2],
                ['Warm days, cool nights and high humidity without rain; shade and dense canopies.', 'نهار دافئ وليل بارد ورطوبة عالية دون مطر؛ الظل وكثافة الأغصان.'],
                ['Prune for air movement, avoid too much nitrogen, spray at the first white patches and repeat.', 'قلّم لتحسين التهوية، وتجنّب الإفراط في النيتروجين، ورش عند ظهور أول بقع بيضاء مع التكرار.'],
                [
                    ['chemical', 'Sulfur', 'الكبريت', [$sulfur], 'Do not spray sulfur above 32 °C or within 2 weeks of an oil spray.', 'لا ترش الكبريت فوق 32 درجة مئوية أو خلال أسبوعين من رش الزيت.'],
                    ['chemical', 'Systemic fungicide', 'مبيد فطري جهازي', [$label('Penconazole'), $label('Hexaconazole'), $label('Azoxystrobin')], 'Alternate groups to avoid resistance.', 'بدّل بين المجموعات لتجنب المقاومة.'],
                    ['biological', 'Potassium bicarbonate', 'بيكربونات البوتاسيوم', [['Potassium bicarbonate', 'spray', 5, 10, 'g_per_l', 3, 7, 0]], null, null],
                ]],
            'anthracnose' => ['fungal', 'Anthracnose', 'الأنثراكنوز', 'Colletotrichum gloeosporioides',
                ['mango', 'banana', 'pomegranate', 'sweet_pepper', 'chili', 'eggplant'],
                ['fruit_dark_sunken_spots' => 5, 'flower_blackening' => 4, 'leaf_dark_spots' => 3, 'shoot_dieback' => 2, 'fruit_drop' => 2],
                ['Rain or dew during flowering and fruit growth, 24–30 °C.', 'الأمطار أو الندى أثناء الإزهار ونمو الثمار، 24–30 درجة مئوية.'],
                ['Remove dead twigs and fallen fruit, spray from flowering, harvest carefully and avoid wounds.', 'أزل الأفرع الجافة والثمار المتساقطة، ورش ابتداءً من الإزهار، واحصد بعناية دون جروح.'],
                [
                    ['chemical', 'Copper', 'النحاس', [$copper], null, null],
                    ['chemical', 'Protective and systemic fungicides', 'مبيدات فطرية وقائية وجهازية', [$mancozeb, $label('Azoxystrobin'), $label('Prochloraz')], null, null],
                    $prune('Cut infected twigs 10–15 cm below the damage and burn them; collect fallen fruit.', 'اقطع الأفرع المصابة أسفل الإصابة بـ 10–15 سم واحرقها؛ واجمع الثمار المتساقطة.'),
                ]],
            'mango_malformation' => ['fungal', 'Mango malformation', 'تشوه المانجو', 'Fusarium mangiferae',
                ['mango'],
                ['shoot_malformed' => 5, 'flower_drop' => 2, 'plant_stunted' => 1],
                ['Spread with infected grafting material and by bud mites.', 'ينتقل بمواد التطعيم المصابة وبحلم البراعم.'],
                ['Cut malformed panicles and shoots with 15–20 cm of healthy wood and burn them; disinfect tools; use clean nursery plants.', 'اقطع النورات والأفرع المشوهة مع 15–20 سم من الخشب السليم واحرقها؛ وعقّم الأدوات؛ واستخدم شتلات سليمة.'],
                [
                    $prune('Prune malformed parts after harvest and again at flowering.', 'قلّم الأجزاء المشوهة بعد الحصاد ومرة أخرى عند الإزهار.'),
                ]],
            'dieback_gummosis' => ['fungal', 'Dieback and gummosis (Lasiodiplodia)', 'موت الأطراف والتصمغ (لازيوديبلوديا)', 'Lasiodiplodia theobromae',
                ['mango', 'orange', 'tangerine', 'grape'],
                ['shoot_dieback' => 5, 'trunk_gum' => 4, 'stem_canker' => 3, 'leaf_drop' => 2],
                ['Stressed trees (drought, heat), pruning wounds and sunburnt bark.', 'الأشجار المجهدة (جفاف، حرارة) وجروح التقليم واللحاء المحروق بالشمس.'],
                ['Cut 10–15 cm below the dead part, paint large cuts, water and feed trees regularly.', 'اقطع أسفل الجزء الميت بـ 10–15 سم، وادهن الجروح الكبيرة، وانتظم في الري والتسميد.'],
                [
                    ['chemical', 'Copper after pruning', 'النحاس بعد التقليم', [$copper, ['Copper oxychloride paste', 'trunk_paint', null, null, null, 1, null, null]], null, null],
                    $prune('Remove and burn dead branches.', 'أزل الأغصان الميتة واحرقها.'),
                ]],
            'citrus_gummosis' => ['fungal', 'Foot rot and gummosis (Phytophthora)', 'تصمغ الحمضيات وتعفن القاعدة (فيتوفثورا)', 'Phytophthora spp.',
                ['orange', 'tangerine'],
                ['trunk_gum' => 5, 'trunk_bark_cracking' => 4, 'root_rot' => 3, 'leaf_yellowing_old' => 2, 'fruit_soft_rot' => 1],
                ['Wet soil around the trunk, flood irrigation touching the trunk, graft union close to the ground.', 'تربة مبللة حول الجذع، وري بالغمر يلامس الجذع، ومنطقة تطعيم قريبة من الأرض.'],
                ['Keep water away from the trunk, scrape infected bark to healthy tissue and paint it, improve drainage.', 'أبعد الماء عن الجذع، واكشط اللحاء المصاب حتى النسيج السليم وادهنه، وحسّن الصرف.'],
                [
                    ['chemical', 'Systemic oomycete fungicide', 'مبيد جهازي للفيتوفثورا', [$label('Fosetyl-aluminium'), $label('Metalaxyl', 'drench')], null, null],
                    ['chemical', 'Copper trunk paint', 'دهان الجذع بالنحاس', [['Copper oxychloride paste', 'trunk_paint', null, null, null, 1, null, null]], null, null],
                ]],
            'citrus_leafminer' => ['pest', 'Citrus leafminer', 'صانعة أنفاق أوراق الحمضيات', 'Phyllocnistis citrella',
                ['orange', 'tangerine'],
                ['leaf_mines' => 5, 'leaf_curl' => 3, 'plant_stunted' => 1],
                ['Each flush of new leaves, mostly in warm months.', 'مع كل دفعة نمو جديدة، خاصة في الأشهر الدافئة.'],
                ['Protect young trees and new flushes; older trees tolerate damage.', 'احمِ الأشجار الصغيرة والنموات الجديدة؛ الأشجار الكبيرة تتحمل الضرر.'],
                [
                    ['chemical', 'Abamectin with oil', 'أبامكتين مع الزيت', [$label('Abamectin'), $oil], 'Spray when new flushes are 1–2 cm long.', 'رش عندما تكون النموات الجديدة بطول 1–2 سم.'],
                ]],
            'aphids' => ['pest', 'Aphids', 'المن', 'Aphididae',
                [],
                ['leaf_insect_colonies' => 5, 'leaf_curl' => 4, 'leaf_honeydew' => 3, 'leaf_sooty_mould' => 2, 'plant_stunted' => 1],
                ['Mild weather and soft new growth; too much nitrogen.', 'الطقس المعتدل والنموات الطرية الجديدة؛ والإفراط في النيتروجين.'],
                ['Encourage ladybirds, remove weeds, spray only when colonies spread.', 'شجّع أبو العيد (الدعسوقة)، وأزل الحشائش، ورش فقط عند انتشار المستعمرات.'],
                [
                    ['biological', 'Neem or soap spray', 'رش النيم أو الصابون', [$neem], null, null],
                    ['chemical', 'Systemic insecticide', 'مبيد حشري جهازي', [$label('Acetamiprid'), $label('Imidacloprid')], 'Not during flowering (bees).', 'لا ترش أثناء الإزهار (النحل).'],
                ]],
            'whitefly' => ['pest', 'Whitefly', 'الذبابة البيضاء', 'Bemisia tabaci',
                self::WHITEFLY_VEGETABLES,
                ['leaf_whiteflies' => 5, 'leaf_honeydew' => 3, 'leaf_sooty_mould' => 3, 'leaf_yellowing_old' => 2],
                ['Hot dry weather; spreads tomato leaf curl virus.', 'الطقس الحار الجاف؛ وتنقل فيروس تجعد أوراق الطماطم.'],
                ['Insect-proof nets in nurseries, yellow sticky traps, remove weeds and old crops.', 'شباك مانعة للحشرات في المشاتل، ومصائد صفراء لاصقة، وإزالة الحشائش وبقايا المحاصيل.'],
                [
                    ['cultural', 'Yellow sticky traps', 'مصائد صفراء لاصقة', [['Yellow sticky trap', 'trap', 40, 60, 'pcs_per_ha', null, null, null]], null, null],
                    ['chemical', 'Insect growth regulator', 'منظم نمو حشري', [$label('Pyriproxyfen'), $label('Spirotetramat')], null, null],
                    ['biological', 'Neem', 'النيم', [$neem], null, null],
                ]],
            'spider_mites' => ['pest', 'Spider mites', 'العنكبوت الأحمر', 'Tetranychus spp.',
                [],
                ['leaf_stippling' => 5, 'leaf_webbing' => 5, 'leaf_drop' => 2, 'leaf_edge_scorch' => 1],
                ['Hot, dry and dusty conditions.', 'الظروف الحارة الجافة المغبرة.'],
                ['Reduce dust, water regularly, spray the underside of leaves.', 'قلّل الغبار، وانتظم في الري، ورش السطح السفلي للأوراق.'],
                [
                    ['chemical', 'Acaricide', 'مبيد أكاروسي', [$label('Abamectin'), $sulfur], 'Alternate products; mites build resistance fast.', 'بدّل بين المبيدات؛ الحلم يكتسب المقاومة بسرعة.'],
                ]],
            'mealybugs' => ['pest', 'Mealybugs', 'البق الدقيقي', 'Pseudococcidae',
                [],
                ['leaf_cottony_masses' => 5, 'leaf_honeydew' => 3, 'leaf_sooty_mould' => 3, 'fruit_drop' => 1],
                ['Warm weather; ants protect them.', 'الطقس الدافئ؛ والنمل يحميها.'],
                ['Control ants, band trunks, prune heavily infested parts.', 'كافح النمل، وضع أحزمة لاصقة على الجذوع، وقلّم الأجزاء شديدة الإصابة.'],
                [
                    ['chemical', 'Oil spray', 'رش الزيت', [$oil, $label('Spirotetramat')], null, null],
                ]],
            'scale_insects' => ['pest', 'Scale insects', 'الحشرات القشرية', 'Coccoidea',
                [],
                ['leaf_scales' => 5, 'leaf_yellowing_old' => 2, 'leaf_honeydew' => 2, 'shoot_dieback' => 2],
                ['Dense, dusty canopies; few natural enemies.', 'الأشجار الكثيفة المغبرة وقلة الأعداء الحيوية.'],
                ['Prune infested twigs, spray oil when crawlers hatch.', 'قلّم الأغصان المصابة، ورش الزيت عند فقس الحوريات.'],
                [
                    ['chemical', 'Oil spray', 'رش الزيت', [$oil], 'Good coverage of twigs and leaves matters more than dose.', 'التغطية الجيدة للأغصان والأوراق أهم من الجرعة.'],
                ]],
            'fruit_flies' => ['pest', 'Fruit flies', 'ذباب الفاكهة', 'Ceratitis capitata, Bactrocera spp.',
                ['mango', 'orange', 'tangerine', 'pomegranate', 'grape'],
                ['fruit_stings' => 5, 'fruit_larvae' => 5, 'fruit_drop' => 3, 'fruit_soft_rot' => 2],
                ['Ripening fruit, warm weather, fallen fruit left on the ground.', 'الثمار في طور النضج، والطقس الدافئ، وترك الثمار المتساقطة على الأرض.'],
                ['Collect fallen fruit and bury it deep, hang traps before ripening, spot-spray bait.', 'اجمع الثمار المتساقطة وادفنها عميقًا، وعلّق المصائد قبل النضج، ورش الطُعم موضعيًا.'],
                [
                    ['cultural', 'Traps', 'المصائد', [['Lure trap (methyl eugenol or protein)', 'trap', 10, 20, 'pcs_per_ha', null, null, null]], null, null],
                    ['biological', 'Bait spray', 'رش الطُعم', [$label('Spinosad bait')], 'Spray spots on the canopy, not the fruit.', 'رش بقعًا على الأشجار وليس على الثمار.'],
                ]],
            'pomegranate_butterfly' => ['pest', 'Pomegranate butterfly', 'فراشة الرمان', 'Deudorix (Virachola) livia',
                ['pomegranate'],
                ['fruit_larvae' => 5, 'fruit_soft_rot' => 3, 'fruit_drop' => 3, 'fruit_cracking' => 1],
                ['Eggs laid on the calyx of young fruit; several generations a year.', 'تضع البيض على كأس الثمار الصغيرة؛ ولها عدة أجيال في السنة.'],
                ['Bag young fruit, remove the calyx stamens, collect and destroy infested fruit.', 'غلّف الثمار الصغيرة، وأزل أسدية الكأس، واجمع الثمار المصابة وأتلفها.'],
                [
                    ['biological', 'Bacillus thuringiensis', 'باسيلس ثورنجينسيس', [$bt], 'Spray from fruit set, aiming at the calyx.', 'رش من العقد مع توجيه الرش نحو الكأس.'],
                    ['cultural', 'Fruit bagging', 'تكييس الثمار', [], 'Bag fruit when it is about 3 cm across.', 'غلّف الثمار عندما يصل قطرها إلى 3 سم تقريبًا.'],
                ]],
            'red_palm_weevil' => ['pest', 'Red palm weevil', 'سوسة النخيل الحمراء', 'Rhynchophorus ferrugineus',
                ['date_palm'],
                ['trunk_bore_holes' => 5, 'crown_collapse' => 4, 'leaf_wilting' => 2, 'plant_collapse' => 2],
                ['Wounds from frond cutting and offshoot removal; young palms are most at risk.', 'جروح قطع السعف وفصل الفسائل؛ والنخيل الصغير أكثر عرضة.'],
                ['Inspect palms often, treat wounds, trap adults, remove and destroy badly infested palms.', 'افحص النخيل باستمرار، وعالج الجروح، واصطد الحشرات الكاملة، وأزل النخيل شديد الإصابة وأتلفه.'],
                [
                    ['cultural', 'Pheromone traps', 'المصائد الفرمونية', [['Pheromone bucket trap', 'trap', 1, 1, 'pcs_per_ha', null, null, null]], 'Change lure and food bait as the maker says.', 'غيّر الفرمون والطُعم الغذائي حسب تعليمات الشركة.'],
                    ['chemical', 'Trunk injection', 'الحقن في الجذع', [$label('Imidacloprid', 'injection')], 'Only by a trained person, as the label says.', 'فقط بواسطة شخص مدرب وحسب الملصق.'],
                ]],
            'dubas_bug' => ['pest', 'Dubas bug', 'حشرة الدوباس', 'Ommatissus lybicus',
                ['date_palm'],
                ['leaf_honeydew' => 5, 'leaf_sooty_mould' => 4, 'leaf_insect_colonies' => 3, 'leaf_yellowing_old' => 2],
                ['Two generations a year (spring and autumn); dense, crowded palms.', 'جيلان في السنة (ربيع وخريف)؛ والنخيل الكثيف المتزاحم.'],
                ['Thin crowded palms, remove old fronds, treat when nymph numbers rise.', 'خفف النخيل المتزاحم، وأزل السعف القديم، وعالج عند ارتفاع أعداد الحوريات.'],
                [
                    ['chemical', 'Insecticide', 'مبيد حشري', [$label('Imidacloprid', 'injection'), $label('Deltamethrin')], null, null],
                    ['biological', 'Neem', 'النيم', [$neem], null, null],
                ]],
            'banana_bunchy_top' => ['viral', 'Banana bunchy top', 'تورد قمة الموز', 'Banana bunchy top virus (BBTV)',
                ['banana'],
                ['leaf_bunched_top' => 5, 'plant_stunted' => 4, 'leaf_streaks' => 2, 'leaf_edge_scorch' => 1],
                ['Spread by the banana aphid and infected suckers.', 'ينتقل بمن الموز والخلفات المصابة.'],
                ['No cure: dig out and destroy infected mats, control aphids, plant clean suckers.', 'لا علاج: اقلع الجور المصابة وأتلفها، وكافح المن، وازرع خلفات سليمة.'],
                [
                    ['cultural', 'Remove infected plants', 'إزالة النباتات المصابة', [], 'Kill aphids on the plant before removing it.', 'اقتل المن على النبات قبل إزالته.'],
                ]],
            'sigatoka' => ['fungal', 'Sigatoka leaf spot', 'تبقع أوراق الموز (سيجاتوكا)', 'Pseudocercospora musae, P. fijiensis',
                ['banana'],
                ['leaf_streaks' => 5, 'leaf_dark_spots' => 3, 'leaf_edge_scorch' => 2, 'leaf_drop' => 1],
                ['Rain, dew and warm humid weather.', 'الأمطار والندى والطقس الدافئ الرطب.'],
                ['Cut off badly spotted leaves, keep good drainage and spacing.', 'اقطع الأوراق شديدة التبقع، وحافظ على صرف جيد ومسافات مناسبة.'],
                [
                    ['chemical', 'Oil and fungicide', 'الزيت والمبيد الفطري', [$oil, $label('Propiconazole'), $mancozeb], null, null],
                    $prune('Remove leaves with more than half the area spotted.', 'أزل الأوراق التي تزيد إصابتها عن نصف مساحتها.'),
                ]],
            'fusarium_wilt' => ['fungal', 'Fusarium wilt', 'الذبول الفيوزاريومي', 'Fusarium oxysporum',
                ['banana', 'tomato', 'cucumber', 'sweet_pepper', 'potato', 'chili', 'eggplant'],
                ['leaf_wilting' => 5, 'stem_brown_inside' => 5, 'leaf_yellowing_old' => 4, 'plant_collapse' => 3],
                ['Warm soil; spreads with infected plants, soil on tools and water.', 'التربة الدافئة؛ وينتشر بالنباتات المصابة والتربة العالقة بالأدوات والمياه.'],
                ['No chemical cure: resistant varieties and rootstocks, clean planting material, rotation, soil solarization.', 'لا يوجد علاج كيميائي: أصناف وأصول مقاومة، ومواد زراعة سليمة، ودورة زراعية، وتعقيم التربة بالتشميس.'],
                [
                    ['cultural', 'Prevention', 'الوقاية', [], 'Remove and destroy wilted plants with their roots; do not move soil from infected areas.', 'اقلع النباتات الذابلة مع جذورها وأتلفها؛ ولا تنقل التربة من المناطق المصابة.'],
                ]],
            'late_blight' => ['fungal', 'Late blight', 'اللفحة المتأخرة', 'Phytophthora infestans',
                ['potato', 'tomato'],
                ['leaf_water_soaked' => 5, 'leaf_mould_underside' => 4, 'tuber_rot' => 3, 'fruit_soft_rot' => 2, 'plant_collapse' => 2],
                ['Cool (10–25 °C), wet weather; can destroy a field within days.', 'الطقس البارد (10–25 درجة مئوية) الرطب؛ وقد يدمر الحقل خلال أيام.'],
                ['Spray before or at the first signs in wet weather, remove volunteer plants, hill up potatoes.', 'رش قبل ظهور الإصابة أو عند أول علاماتها في الطقس الرطب، وأزل النباتات النابتة ذاتيًا، وحضّن البطاطس بالتربة.'],
                [
                    ['chemical', 'Protective fungicide', 'مبيد فطري وقائي', [$mancozeb, $copper], null, null],
                    ['chemical', 'Systemic fungicide', 'مبيد فطري جهازي', [$label('Metalaxyl + mancozeb'), $label('Cymoxanil + mancozeb')], 'Use systemic products at most 3 times a season.', 'استخدم المبيدات الجهازية 3 مرات على الأكثر في الموسم.'],
                ]],
            'early_blight' => ['fungal', 'Early blight', 'اللفحة المبكرة', 'Alternaria solani',
                ['tomato', 'potato', 'eggplant'],
                ['leaf_concentric_rings' => 5, 'leaf_yellowing_old' => 3, 'leaf_drop' => 2, 'fruit_dark_sunken_spots' => 2],
                ['Warm weather with dew; weak or old plants.', 'الطقس الدافئ مع الندى؛ والنباتات الضعيفة أو المسنة.'],
                ['Rotation, remove lower infected leaves, balanced feeding, avoid wetting leaves.', 'الدورة الزراعية، وإزالة الأوراق السفلى المصابة، والتسميد المتوازن، وتجنب بلل الأوراق.'],
                [
                    ['chemical', 'Protective fungicide', 'مبيد فطري وقائي', [$mancozeb, $copper, $label('Azoxystrobin')], null, null],
                ]],
            'downy_mildew' => ['fungal', 'Downy mildew', 'البياض الزغبي', 'Pseudoperonospora cubensis, Plasmopara viticola, Peronospora destructor',
                ['cucumber', 'grape', 'onion', 'zucchini'],
                ['leaf_yellow_spots_upper' => 5, 'leaf_mould_underside' => 4, 'leaf_drop' => 2],
                ['Leaves wet for hours, cool nights and high humidity.', 'بقاء الأوراق مبللة لساعات، وليالي باردة ورطوبة عالية.'],
                ['Improve air movement, water the soil not the leaves, spray at the first spots.', 'حسّن التهوية، واسقِ التربة لا الأوراق، ورش عند ظهور أول البقع.'],
                [
                    ['chemical', 'Protective fungicide', 'مبيد فطري وقائي', [$copper, $mancozeb], null, null],
                    ['chemical', 'Systemic fungicide', 'مبيد فطري جهازي', [$label('Metalaxyl + mancozeb'), $label('Fosetyl-aluminium')], null, null],
                ]],
            'grey_mould' => ['fungal', 'Grey mould', 'العفن الرمادي', 'Botrytis cinerea',
                ['grape', 'tomato', 'cucumber', 'sweet_pepper', 'pomegranate', 'zucchini', 'chili', 'eggplant'],
                ['fruit_grey_mould' => 5, 'fruit_soft_rot' => 3, 'flower_drop' => 1],
                ['Cool humid weather, dense plants, wounds; greenhouses with poor ventilation.', 'الطقس البارد الرطب، وكثافة النباتات، والجروح؛ والبيوت المحمية سيئة التهوية.'],
                ['Ventilate greenhouses, remove infected parts, avoid wounds and overhead watering.', 'هوِّ البيوت المحمية، وأزل الأجزاء المصابة، وتجنب الجروح والري بالرش.'],
                [
                    ['chemical', 'Fungicide', 'مبيد فطري', [$label('Fenhexamid'), $label('Cyprodinil + fludioxonil')], null, null],
                    $prune('Remove infected fruit and leaves in closed bags.', 'أزل الثمار والأوراق المصابة في أكياس مغلقة.'),
                ]],
            'tomato_leaf_curl' => ['viral', 'Tomato yellow leaf curl', 'تجعد واصفرار أوراق الطماطم', 'Tomato yellow leaf curl virus (TYLCV)',
                ['tomato'],
                ['leaf_curl' => 5, 'plant_stunted' => 4, 'leaf_small_pale' => 3, 'flower_drop' => 3, 'leaf_whiteflies' => 2],
                ['Spread by whitefly; worst in hot, dry months.', 'ينتقل بالذبابة البيضاء؛ ويشتد في الأشهر الحارة الجافة.'],
                ['No cure: resistant varieties, nets over nurseries, control whitefly, pull out infected plants early.', 'لا علاج: أصناف مقاومة، وشباك فوق المشاتل، ومكافحة الذبابة البيضاء، وقلع النباتات المصابة مبكرًا.'],
                [
                    ['cultural', 'Prevention', 'الوقاية', [['Yellow sticky trap', 'trap', 40, 60, 'pcs_per_ha', null, null, null]], 'Treat as whitefly control.', 'تعامل معه كمكافحة للذبابة البيضاء.'],
                ]],
            'mosaic_virus' => ['viral', 'Mosaic viruses', 'فيروسات التبرقش (الموزاييك)', 'CMV, ToMV and related viruses',
                ['tomato', 'cucumber', 'sweet_pepper', 'banana', 'zucchini', 'chili'],
                ['leaf_mosaic' => 5, 'plant_stunted' => 3, 'leaf_curl' => 2, 'fruit_scarring' => 1],
                ['Spread by aphids, hands and tools, and infected seed.', 'ينتقل بالمن والأيدي والأدوات والبذور المصابة.'],
                ['No cure: clean seed, wash hands and tools, control aphids and weeds, remove infected plants.', 'لا علاج: بذور سليمة، وغسل الأيدي والأدوات، ومكافحة المن والحشائش، وإزالة النباتات المصابة.'],
                [
                    ['cultural', 'Hygiene', 'النظافة', [], 'Remove infected plants and weeds around the field.', 'أزل النباتات المصابة والحشائش حول الحقل.'],
                ]],
            'tuta_absoluta' => ['pest', 'Tomato leafminer (Tuta)', 'حافرة أوراق الطماطم (توتا)', 'Tuta absoluta',
                ['tomato', 'potato', 'eggplant'],
                ['leaf_mines' => 5, 'fruit_larvae' => 4, 'leaf_chewed' => 2, 'shoot_dieback' => 1],
                ['Warm weather, all year in greenhouses.', 'الطقس الدافئ، وطوال العام في البيوت المحمية.'],
                ['Pheromone traps, nets, remove infested leaves and fruit, rotate insecticide groups.', 'مصائد فرمونية، وشباك، وإزالة الأوراق والثمار المصابة، والتبديل بين مجموعات المبيدات.'],
                [
                    ['cultural', 'Pheromone traps', 'المصائد الفرمونية', [['Tuta pheromone trap', 'trap', 20, 40, 'pcs_per_ha', null, null, null]], null, null],
                    ['biological', 'Bacillus thuringiensis', 'باسيلس ثورنجينسيس', [$bt], null, null],
                    ['chemical', 'Insecticide', 'مبيد حشري', [$label('Spinosad'), $label('Chlorantraniliprole'), $label('Emamectin benzoate')], null, null],
                ]],
            'root_knot_nematode' => ['pest', 'Root-knot nematodes', 'نيماتودا تعقد الجذور', 'Meloidogyne spp.',
                [],
                ['root_galls' => 5, 'plant_stunted' => 4, 'leaf_wilting' => 2, 'leaf_yellowing_old' => 2],
                ['Sandy, warm soils; repeated planting of the same crop.', 'التربة الرملية الدافئة؛ وتكرار زراعة نفس المحصول.'],
                ['Rotation with grasses, soil solarization, resistant rootstocks, add organic matter.', 'الدورة مع النجيليات، وتعقيم التربة بالتشميس، وأصول مقاومة، وإضافة المادة العضوية.'],
                [
                    ['cultural', 'Soil solarization', 'تعقيم التربة بالتشميس', [], 'Cover wet soil with clear plastic for 4–6 weeks in the hottest months.', 'غطِّ التربة الرطبة بالبلاستيك الشفاف 4–6 أسابيع في أشد الأشهر حرارة.'],
                    ['chemical', 'Nematicide', 'مبيد نيماتودي', [$label('Fluopyram', 'fertigation'), $label('Oxamyl', 'soil_application')], null, null],
                ]],
            'thrips' => ['pest', 'Thrips', 'التربس', 'Thrips tabaci, Frankliniella occidentalis',
                ['onion', 'sweet_pepper', 'cucumber', 'tomato', 'chili', 'eggplant'],
                ['leaf_silvering' => 5, 'leaf_curl' => 2, 'fruit_scarring' => 2, 'plant_stunted' => 2],
                ['Hot dry weather.', 'الطقس الحار الجاف.'],
                ['Blue sticky traps, remove weeds, spray the leaf bases and new growth.', 'مصائد زرقاء لاصقة، وإزالة الحشائش، ورش قواعد الأوراق والنموات الجديدة.'],
                [
                    ['cultural', 'Blue sticky traps', 'مصائد زرقاء لاصقة', [['Blue sticky trap', 'trap', 40, 60, 'pcs_per_ha', null, null, null]], null, null],
                    ['chemical', 'Insecticide', 'مبيد حشري', [$label('Spinosad'), $label('Abamectin')], null, null],
                ]],
            'coffee_leaf_rust' => ['fungal', 'Coffee leaf rust', 'صدأ أوراق البن', 'Hemileia vastatrix',
                ['coffee'],
                ['leaf_orange_pustules' => 5, 'leaf_drop' => 4, 'leaf_yellow_spots_upper' => 3, 'shoot_dieback' => 1],
                ['Rainy season, warm humid weather, heavy crop load.', 'موسم الأمطار، والطقس الدافئ الرطب، والحمل الثقيل.'],
                ['Shade management, balanced feeding, copper sprays before and during the rains.', 'تنظيم الظل، والتسميد المتوازن، ورش النحاس قبل الأمطار وأثناءها.'],
                [
                    ['chemical', 'Copper', 'النحاس', [$copper], null, null],
                    ['chemical', 'Systemic fungicide', 'مبيد فطري جهازي', [$label('Triadimefon'), $label('Cyproconazole')], null, null],
                ]],
            'coffee_berry_borer' => ['pest', 'Coffee berry borer', 'حفار ثمار البن', 'Hypothenemus hampei',
                ['coffee'],
                ['fruit_tip_hole' => 5, 'fruit_drop' => 3, 'fruit_soft_rot' => 1],
                ['Berries left on trees or on the ground after harvest.', 'بقاء الحبات على الأشجار أو الأرض بعد الحصاد.'],
                ['Pick all remaining berries after harvest, collect fallen berries, use traps.', 'اقطف كل الحبات المتبقية بعد الحصاد، واجمع الحبات المتساقطة، واستخدم المصائد.'],
                [
                    ['cultural', 'Strip picking and traps', 'القطف الكامل والمصائد', [['Alcohol lure trap', 'trap', 16, 25, 'pcs_per_ha', null, null, null]], null, null],
                    ['biological', 'Beauveria bassiana', 'فطر بوفيريا باسيانا', [$label('Beauveria bassiana')], null, null],
                ]],
            'nitrogen_deficiency' => ['nutrient_deficiency', 'Nitrogen deficiency', 'نقص النيتروجين', null,
                [],
                ['leaf_yellowing_old' => 5, 'plant_stunted' => 3, 'leaf_small_pale' => 3],
                ['Sandy soils, heavy rain or over-watering, low organic matter.', 'التربة الرملية، والأمطار الغزيرة أو الإفراط في الري، وقلة المادة العضوية.'],
                ['Feed nitrogen in small, frequent doses; add compost or manure.', 'أضف النيتروجين على دفعات صغيرة متكررة؛ وأضف السماد العضوي.'],
                [
                    ['chemical', 'Nitrogen fertilizer', 'سماد نيتروجيني', [$label('Urea or ammonium sulfate', 'fertigation')], 'Dose from the fertilization plan or a soil test.', 'الجرعة حسب خطة التسميد أو تحليل التربة.'],
                ]],
            'iron_deficiency' => ['nutrient_deficiency', 'Iron deficiency (lime-induced chlorosis)', 'نقص الحديد (الاصفرار الجيري)', null,
                [],
                ['leaf_yellow_young_green_veins' => 5, 'leaf_small_pale' => 2, 'shoot_dieback' => 1],
                ['Alkaline, limy or waterlogged soils.', 'التربة القلوية أو الجيرية أو المشبعة بالماء.'],
                ['Use chelated iron suited to alkaline soil, improve drainage, add organic matter.', 'استخدم حديدًا مخلبيًا مناسبًا للتربة القلوية، وحسّن الصرف، وأضف المادة العضوية.'],
                [
                    ['chemical', 'Chelated iron', 'حديد مخلبي', [$label('Iron chelate (Fe-EDDHA)', 'fertigation'), $label('Iron chelate (foliar)')], null, null],
                ]],
            'magnesium_deficiency' => ['nutrient_deficiency', 'Magnesium deficiency', 'نقص المغنيسيوم', null,
                [],
                ['leaf_yellow_between_veins_old' => 5, 'leaf_drop' => 2],
                ['Sandy acid soils; heavy potassium feeding.', 'التربة الرملية الحامضية؛ والإفراط في التسميد بالبوتاسيوم.'],
                ['Add magnesium sulfate to the soil or as a foliar spray.', 'أضف كبريتات المغنيسيوم للتربة أو رشًا على الأوراق.'],
                [
                    ['chemical', 'Magnesium sulfate', 'كبريتات المغنيسيوم', [['Magnesium sulfate', 'spray', 10, 20, 'g_per_l', 2, 14, 0]], null, null],
                ]],
            'potassium_deficiency' => ['nutrient_deficiency', 'Potassium deficiency', 'نقص البوتاسيوم', null,
                [],
                ['leaf_edge_scorch' => 5, 'leaf_yellowing_old' => 2, 'plant_stunted' => 1],
                ['Sandy soils and heavy crops.', 'التربة الرملية والمحاصيل الغزيرة.'],
                ['Feed potassium, especially during fruit growth.', 'أضف البوتاسيوم خاصة أثناء نمو الثمار.'],
                [
                    ['chemical', 'Potassium fertilizer', 'سماد بوتاسي', [$label('Potassium sulfate', 'fertigation')], 'Dose from the fertilization plan or a soil test.', 'الجرعة حسب خطة التسميد أو تحليل التربة.'],
                ]],
            'blossom_end_rot' => ['physiological', 'Blossom-end rot', 'تعفن الطرف الزهري', null,
                ['tomato', 'sweet_pepper', 'zucchini', 'chili', 'eggplant'],
                ['fruit_blossom_end_rot' => 5, 'fruit_drop' => 1],
                ['Uneven watering and heat, so calcium does not reach the fruit.', 'عدم انتظام الري والحرارة، فلا يصل الكالسيوم إلى الثمار.'],
                ['Water evenly, mulch, avoid too much nitrogen; calcium sprays help young fruit.', 'انتظم في الري، واستخدم الغطاء العضوي، وتجنب الإفراط في النيتروجين؛ ورش الكالسيوم يفيد الثمار الصغيرة.'],
                [
                    ['chemical', 'Calcium spray', 'رش الكالسيوم', [$label('Calcium nitrate')], null, null],
                    ['cultural', 'Even watering', 'انتظام الري', [], null, null],
                ]],
            'sunburn' => ['physiological', 'Sunburn', 'لفحة الشمس', null,
                ['pomegranate', 'mango', 'sweet_pepper', 'tomato', 'grape', 'chili', 'eggplant'],
                ['fruit_sunburn' => 5, 'fruit_cracking' => 1],
                ['Strong sun and heat on exposed fruit; leaf loss.', 'الشمس القوية والحرارة على الثمار المكشوفة؛ وتساقط الأوراق.'],
                ['Keep leaf cover over fruit, shade nets, kaolin clay spray.', 'حافظ على الأوراق فوق الثمار، واستخدم شباك التظليل، ورش طين الكاولين.'],
                [
                    ['cultural', 'Kaolin clay', 'طين الكاولين', [['Kaolin clay', 'spray', 30, 50, 'g_per_l', 3, 14, 0]], null, null],
                ]],
            'fruit_cracking' => ['physiological', 'Fruit cracking', 'تشقق الثمار', null,
                ['pomegranate', 'tomato', 'orange'],
                ['fruit_cracking' => 5, 'fruit_soft_rot' => 1],
                ['A heavy watering or rain after a dry spell; big day–night temperature swings.', 'ري غزير أو مطر بعد فترة جفاف؛ وتقلبات كبيرة بين حرارة النهار والليل.'],
                ['Water regularly, especially as fruit ripens; balanced potassium and calcium.', 'انتظم في الري خاصة عند نضج الثمار؛ وتوازن البوتاسيوم والكالسيوم.'],
                [
                    ['cultural', 'Regular watering', 'انتظام الري', [], null, null],
                ]],
            'phytophthora_blight' => ['fungal', 'Phytophthora blight and crown rot', 'لفحة فيتوفثورا وتعفن التاج', 'Phytophthora capsici',
                ['chili', 'sweet_pepper', 'zucchini', 'eggplant'],
                ['stem_base_rot' => 5, 'plant_collapse' => 4, 'leaf_wilting' => 3, 'fruit_soft_rot' => 2],
                ['Warm, waterlogged soil; flood irrigation that carries it from plant to plant.', 'التربة الدافئة المشبعة بالماء؛ والري بالغمر الذي ينقله من نبات إلى آخر.'],
                ['Plant on raised beds, keep water off the stems, improve drainage, rotate away from peppers and cucurbits for 3 years.', 'ازرع على مصاطب مرتفعة، وأبعد الماء عن السيقان، وحسّن الصرف، ولا تزرع الفلفل أو القرعيات في المكان نفسه لمدة 3 سنوات.'],
                [
                    ['chemical', 'Systemic oomycete fungicide', 'مبيد جهازي للفيتوفثورا', [$label('Metalaxyl', 'drench'), $label('Fosetyl-aluminium')], null, null],
                    ['cultural', 'Drainage and hygiene', 'الصرف والنظافة', [], 'Remove collapsed plants with their roots and do not let water run from them to healthy rows.', 'اقلع النباتات المنهارة مع جذورها، ولا تدع الماء يجري منها إلى الصفوف السليمة.'],
                ]],
            'chili_leaf_curl' => ['viral', 'Chili leaf curl', 'تجعد أوراق الفلفل الحار', 'Chilli leaf curl virus (ChiLCV) and related begomoviruses',
                ['chili'],
                ['leaf_curl' => 5, 'plant_stunted' => 4, 'leaf_small_pale' => 3, 'leaf_whiteflies' => 2, 'flower_drop' => 2],
                ['Spread by whitefly; worst in hot, dry months.', 'ينتقل بالذبابة البيضاء؛ ويشتد في الأشهر الحارة الجافة.'],
                ['No cure: nets over nurseries, control whitefly, remove weeds, pull out infected plants early.', 'لا علاج: شباك فوق المشاتل، ومكافحة الذبابة البيضاء، وإزالة الحشائش، وقلع النباتات المصابة مبكرًا.'],
                [
                    ['cultural', 'Prevention', 'الوقاية', [['Yellow sticky trap', 'trap', 40, 60, 'pcs_per_ha', null, null, null]], 'Treat as whitefly control.', 'تعامل معه كمكافحة للذبابة البيضاء.'],
                ]],
            'cucurbit_fruit_fly' => ['pest', 'Cucurbit fruit fly', 'ذبابة ثمار القرعيات', 'Dacus ciliatus',
                ['zucchini', 'cucumber'],
                ['fruit_stings' => 5, 'fruit_larvae' => 5, 'fruit_soft_rot' => 3, 'fruit_drop' => 2],
                ['Warm weather; damaged fruit left in the field.', 'الطقس الدافئ؛ وترك الثمار المصابة في الحقل.'],
                ['Pick often, collect stung fruit and bury it deep, net small plots, spot-spray bait.', 'اقطف باستمرار، واجمع الثمار الملسوعة وادفنها عميقًا، وغطِّ المساحات الصغيرة بالشباك، ورش الطُعم موضعيًا.'],
                [
                    ['cultural', 'Collect damaged fruit', 'جمع الثمار المصابة', [], 'Bury it at least 50 cm deep or seal it in plastic bags in the sun.', 'ادفنها على عمق 50 سم على الأقل أو أغلق عليها في أكياس بلاستيكية تحت الشمس.'],
                    ['biological', 'Bait spray', 'رش الطُعم', [$label('Spinosad bait')], 'Spray spots on the leaves, not the fruit.', 'رش بقعًا على الأوراق وليس على الثمار.'],
                ]],
            'verticillium_wilt' => ['fungal', 'Verticillium wilt', 'ذبول الفيرتيسيليوم', 'Verticillium dahliae',
                ['eggplant'],
                ['leaf_wilting' => 5, 'leaf_edge_scorch' => 4, 'leaf_yellowing_old' => 4, 'stem_brown_inside' => 4, 'plant_stunted' => 2],
                ['Cool to mild soil (20–25 °C); fields that grew eggplant, tomato or potato before.', 'التربة المعتدلة (20–25 درجة مئوية)؛ والحقول التي زُرعت بالباذنجان أو الطماطم أو البطاطس من قبل.'],
                ['No chemical cure: long rotation with cereals, soil solarization, grafting on resistant rootstock.', 'لا يوجد علاج كيميائي: دورة طويلة مع الحبوب، وتعقيم التربة بالتشميس، والتطعيم على أصول مقاومة.'],
                [
                    ['cultural', 'Prevention', 'الوقاية', [], 'Remove wilted plants with their roots; do not move soil from infected areas.', 'اقلع النباتات الذابلة مع جذورها؛ ولا تنقل التربة من المناطق المصابة.'],
                ]],
            'carrot_leaf_blight' => ['fungal', 'Carrot leaf blight', 'لفحة أوراق الجزر', 'Alternaria dauci, Cercospora carotae',
                ['carrot'],
                ['leaf_dark_spots' => 5, 'leaf_edge_scorch' => 4, 'leaf_yellowing_old' => 2],
                ['Warm weather with long hours of dew, rain or sprinkler water on the leaves.', 'الطقس الدافئ مع بقاء الندى أو المطر أو ماء الرش على الأوراق لساعات طويلة.'],
                ['Clean seed, 2–3 year rotation, water early in the day, bury crop remains.', 'بذور سليمة، ودورة زراعية من سنتين إلى 3 سنوات، والري في الصباح الباكر، ودفن بقايا المحصول.'],
                [
                    ['chemical', 'Protective fungicide', 'مبيد فطري وقائي', [$copper, $mancozeb, $label('Azoxystrobin')], null, null],
                ]],
            'carrot_soft_rot' => ['bacterial', 'Bacterial soft rot', 'التعفن الطري البكتيري', 'Pectobacterium carotovorum',
                ['carrot'],
                ['root_rot' => 5, 'leaf_wilting' => 3, 'leaf_yellowing_old' => 2],
                ['Warm, waterlogged soil; wounds from tools and insects; roots stored wet.', 'التربة الدافئة المشبعة بالماء؛ والجروح من الأدوات والحشرات؛ وتخزين الجذور مبللة.'],
                ['Good drainage, lift carefully in dry soil, throw out damaged roots, store dry and cool.', 'صرف جيد، وقلع بعناية في تربة جافة، واستبعاد الجذور المجروحة، والتخزين في مكان جاف وبارد.'],
                [
                    ['cultural', 'Hygiene', 'النظافة', [], 'No spray cures it. Remove rotten roots from the field and the store.', 'لا يوجد رش يعالجه. أزل الجذور المتعفنة من الحقل والمخزن.'],
                ]],
            'root_forking_cracking' => ['physiological', 'Forked or cracked roots', 'تفرع الجذور أو تشققها', null,
                ['carrot'],
                ['root_forked' => 5, 'root_cracked' => 5],
                ['Stony or compacted soil and fresh manure (forking); heavy watering after a dry spell (cracking).', 'التربة الحجرية أو المتماسكة والسماد البلدي الطازج (التفرع)؛ والري الغزير بعد فترة جفاف (التشقق).'],
                ['Loosen soil 25–30 cm deep, use only well-rotted manure, sow in place without transplanting, water evenly.', 'فكّك التربة بعمق 25–30 سم، واستخدم سمادًا بلديًا متحللًا جيدًا فقط، وازرع البذور في مكانها دون شتل، وانتظم في الري.'],
                [
                    ['cultural', 'Soil preparation and even watering', 'تجهيز التربة وانتظام الري', [], null, null],
                ]],
        ];
    }

    public function run(): void
    {
        DB::transaction(function (): void {
            $symptoms = $this->symptoms();
            $crops = Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->whereNull('deleted_at')
                ->pluck('id', 'code');

            $sort = 0;
            foreach (self::conditions() as $code => [$type, $en, $ar, $scientific, $cropCodes, $signs, $favourable, $management, $treatments]) {
                $sort += 10;
                $exists = HealthCondition::query()->withoutGlobalScopes()->whereNull('organization_id')
                    ->where('code', $code)->exists();
                if ($exists) {
                    continue;
                }

                $condition = HealthCondition::query()->create([
                    'code' => $code,
                    'type' => $type,
                    'name_translations' => ['en' => $en, 'ar' => $ar],
                    'scientific_name' => $scientific,
                    'favourable_conditions_translations' => ['en' => $favourable[0], 'ar' => $favourable[1]],
                    'management_translations' => ['en' => $management[0], 'ar' => $management[1]],
                    'needs_review' => true,
                    'sort' => $sort,
                ]);

                foreach ($signs as $symptomCode => $weight) {
                    $condition->symptomLinks()->create(['symptom_id' => $symptoms[$symptomCode], 'weight' => $weight]);
                }
                foreach ($cropCodes as $cropCode) {
                    if (isset($crops[$cropCode])) {
                        $condition->cropLinks()->create(['crop_id' => $crops[$cropCode]]);
                    }
                }
                foreach ($treatments as $i => [$kind, $tEn, $tAr, $lines, $notesEn, $notesAr]) {
                    $treatment = $condition->treatments()->create([
                        'kind' => $kind,
                        'name_translations' => ['en' => $tEn, 'ar' => $tAr],
                        'notes_translations' => array_filter(['en' => $notesEn, 'ar' => $notesAr]),
                        'sort' => $i,
                    ]);
                    foreach ($lines as $j => [$ingredient, $method, $min, $max, $unit, $repeats, $interval, $phi]) {
                        $treatment->lines()->create([
                            'active_ingredient' => $ingredient,
                            'method' => $method,
                            'dose_min' => $min,
                            'dose_max' => $max,
                            'dose_unit' => $unit,
                            'repeats' => $repeats,
                            'interval_days' => $interval,
                            'phi_days' => $phi,
                            'sort' => $j,
                        ]);
                    }
                }
            }
        });
    }

    /**
     * Links crops added after launch to the conditions that already exist. Only for the
     * migration that adds the crops: run() never touches existing conditions, so a link an
     * admin removes later stays removed.
     *
     * @param  list<string>  $cropCodes
     */
    public function linkCrops(array $cropCodes): void
    {
        $crops = Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->whereNull('deleted_at')
            ->whereIn('code', $cropCodes)->pluck('id', 'code');

        foreach (self::conditions() as $code => $definition) {
            $wanted = $crops->only($definition[4]);
            if ($wanted->isEmpty()) {
                continue;
            }
            $condition = HealthCondition::query()->withoutGlobalScopes()->whereNull('organization_id')->whereNull('deleted_at')
                ->where('code', $code)->first();
            // A condition without crops already applies to every crop.
            if (! $condition || ! $condition->cropLinks()->exists()) {
                continue;
            }
            foreach ($wanted as $cropId) {
                $condition->cropLinks()->firstOrCreate(['crop_id' => $cropId]);
            }
        }
    }

    /** @return array<string, string> code => id */
    private function symptoms(): array
    {
        $ids = [];
        $sort = 0;
        foreach (self::SYMPTOMS as $code => [$part, $en, $ar]) {
            $sort += 10;
            $symptom = Symptom::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->first()
                ?? Symptom::query()->create([
                    'code' => $code,
                    'affected_part' => $part,
                    'name_translations' => ['en' => $en, 'ar' => $ar],
                    'sort' => $sort,
                ]);
            $ids[$code] = $symptom->id;
        }

        return $ids;
    }

    /** @return list<string> */
    public static function conditionCodes(): array
    {
        return array_keys(self::conditions());
    }
}
