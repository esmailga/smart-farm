<?php

namespace App\Domains\Farms\Services;

use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Enums\PlantStatus;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Plant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Reads plants from CSV (one row per plant with latitude / longitude), GeoJSON,
 * KML or KMZ (one point per plant) and checks every row before anything is saved.
 * CSV headers may be in English or Arabic; Arabic-Indic digits are accepted.
 */
class PlantImporter
{
    public const EXTENSIONS = ['csv', 'txt', ...GeoFileReader::EXTENSIONS];

    /** Accepted header names (lower case) for each field. */
    public const HEADERS = [
        'latitude' => ['latitude', 'lat', 'y', 'خط العرض', 'العرض'],
        'longitude' => ['longitude', 'lng', 'lon', 'long', 'x', 'خط الطول', 'الطول'],
        'tag_code' => ['tag_code', 'tag', 'code', 'qr', 'الرمز', 'رمز البطاقة', 'الكود'],
        'row_no' => ['row_no', 'row', 'الصف', 'رقم الصف'],
        'position_no' => ['position_no', 'position', 'pos', 'الموقع', 'الترتيب', 'رقم النبتة'],
        'status' => ['status', 'الحالة'],
        'planted_at' => ['planted_at', 'planted', 'planting_date', 'تاريخ الزراعة'],
        'notes' => ['notes', 'note', 'description', 'name', 'ملاحظات', 'الوصف', 'الاسم'],
        'crop' => ['crop', 'crop_code', 'species', 'المحصول', 'النوع'],
        'variety' => ['variety', 'cultivar', 'الصنف'],
    ];

    public const TEMPLATE_COLUMNS = ['latitude', 'longitude', 'tag_code', 'row_no', 'position_no', 'status', 'planted_at', 'crop', 'variety', 'notes'];

    public function __construct(
        private readonly GeoFileReader $reader,
        private readonly CropCatalogue $catalogue,
    ) {}

    /**
     * @return array{rows: list<array<string, mixed>>, errors: list<array{line: int, message: string}>, total: int}
     */
    public function read(Farm $farm, UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());

        $records = in_array($extension, ['csv', 'txt'], true)
            ? $this->csvRecords((string) file_get_contents($file->getRealPath()))
            : $this->featureRecords($this->reader->read($file));

        return $this->validate($farm, $records);
    }

    /** @return list<array{line: int, values: array<string, mixed>}> */
    public function csvRecords(string $content): array
    {
        $content = str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $lines = array_values(array_filter($lines, fn (string $l) => trim($l) !== ''));

        if (count($lines) < 2) {
            throw ValidationException::withMessages(['file' => __('messages.import_no_features')]);
        }

        // Excel set to Arabic often saves with semicolons.
        $delimiter = substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : ',';
        $header = array_map(fn ($h) => mb_strtolower(trim((string) $h)), str_getcsv($lines[0], $delimiter, '"', ''));

        $columns = [];
        foreach (self::HEADERS as $field => $aliases) {
            foreach ($header as $index => $name) {
                if (in_array($name, $aliases, true)) {
                    $columns[$field] = $index;
                    break;
                }
            }
        }

        if (! isset($columns['latitude'], $columns['longitude'])) {
            throw ValidationException::withMessages(['file' => __('messages.import_missing_columns')]);
        }

        $records = [];
        foreach (array_slice($lines, 1) as $i => $line) {
            $cells = str_getcsv($line, $delimiter, '"', '');
            $values = [];
            foreach ($columns as $field => $index) {
                $values[$field] = isset($cells[$index]) ? trim((string) $cells[$index]) : null;
            }
            $records[] = ['line' => $i + 2, 'values' => $values];
        }

        return $records;
    }

    /**
     * @param  list<array{geometry: array<string, mixed>, properties: array<string, mixed>}>  $features
     * @return list<array{line: int, values: array<string, mixed>}>
     */
    private function featureRecords(array $features): array
    {
        $records = [];
        foreach ($features as $i => $feature) {
            if (($feature['geometry']['type'] ?? null) !== 'Point') {
                continue;
            }
            $props = array_change_key_case($feature['properties'], CASE_LOWER);
            $values = [
                'longitude' => $feature['geometry']['coordinates'][0] ?? null,
                'latitude' => $feature['geometry']['coordinates'][1] ?? null,
            ];
            foreach (self::HEADERS as $field => $aliases) {
                if (isset($values[$field])) {
                    continue;
                }
                foreach ($aliases as $alias) {
                    if (isset($props[$alias]) && is_scalar($props[$alias])) {
                        $values[$field] = trim((string) $props[$alias]);
                        break;
                    }
                }
            }
            $records[] = ['line' => $i + 1, 'values' => $values];
        }

        if ($records === []) {
            throw ValidationException::withMessages(['file' => __('messages.import_no_points')]);
        }

        return $records;
    }

    /**
     * @param  list<array{line: int, values: array<string, mixed>}>  $records
     * @return array{rows: list<array<string, mixed>>, errors: list<array{line: int, message: string}>, total: int}
     */
    public function validate(Farm $farm, array $records): array
    {
        if (count($records) > PlantPlacement::MAX_BATCH) {
            throw ValidationException::withMessages(['file' => __('messages.too_many_plants', ['max' => PlantPlacement::MAX_BATCH])]);
        }

        $statuses = $this->statusLookup();
        $tags = array_values(array_filter(array_map(
            fn (array $r) => TagCodeGenerator::normalize((string) ($r['values']['tag_code'] ?? '')),
            $records,
        )));
        $taken = $tags === [] ? [] : array_flip(Plant::query()->withoutGlobalScopes()
            ->where('organization_id', $farm->organization_id)->whereNull('deleted_at')
            ->whereIn('tag_code', $tags)->pluck('tag_code')->all());

        $rows = [];
        $errors = [];
        $seen = [];

        foreach ($records as ['line' => $line, 'values' => $v]) {
            $v = array_map(fn ($value) => is_string($value) ? $this->westernDigits($value) : $value, $v);
            $fail = function (string $key, array $replace = []) use (&$errors, $line): void {
                $errors[] = ['line' => $line, 'message' => __('messages.'.$key, $replace)];
            };

            $before = count($errors);

            if (! GeoJson::validLatitude($v['latitude'] ?? null) || ! GeoJson::validLongitude($v['longitude'] ?? null)) {
                $fail('import_bad_coordinates');
            }

            $tag = TagCodeGenerator::normalize((string) ($v['tag_code'] ?? ''));
            if ($tag !== '') {
                if (mb_strlen($tag) > 32) {
                    $fail('import_tag_too_long');
                } elseif (isset($seen[$tag])) {
                    $fail('import_tag_repeated', ['tag' => $tag, 'line' => $seen[$tag]]);
                } elseif (isset($taken[$tag])) {
                    $fail('import_tag_taken', ['tag' => $tag]);
                }
                $seen[$tag] ??= $line;
            }

            $status = null;
            if (filled($v['status'] ?? null)) {
                $status = $statuses[mb_strtolower((string) $v['status'])] ?? null;
                if ($status === null) {
                    $fail('import_bad_status', ['value' => (string) $v['status']]);
                }
            }

            $plantedAt = null;
            if (filled($v['planted_at'] ?? null)) {
                try {
                    $plantedAt = Carbon::createFromFormat('!Y-m-d', (string) $v['planted_at'])->toDateString();
                    if ($plantedAt !== trim((string) $v['planted_at'])) {
                        // Month 13 or 31 February would quietly become another day.
                        $plantedAt = null;
                        $fail('import_bad_date', ['value' => (string) $v['planted_at']]);
                    }
                } catch (Throwable) {
                    $fail('import_bad_date', ['value' => (string) $v['planted_at']]);
                }
            }

            $numbers = [];
            foreach (['row_no', 'position_no'] as $field) {
                $value = $v[$field] ?? null;
                if (blank($value)) {
                    $numbers[$field] = null;
                } elseif (ctype_digit((string) $value) && (int) $value > 0 && (int) $value < 1_000_000) {
                    $numbers[$field] = (int) $value;
                } else {
                    $fail('import_bad_number', ['value' => (string) $value]);
                }
            }

            $crop = ['crop_id' => null, 'crop_variety_id' => null];
            if (filled($v['crop'] ?? null)) {
                $match = $this->catalogue->match($farm->organization_id, (string) $v['crop'], isset($v['variety']) ? (string) $v['variety'] : null);
                if (is_string($match)) {
                    $errors[] = ['line' => $line, 'message' => $match];
                } else {
                    $crop = $match;
                }
            } elseif (filled($v['variety'] ?? null)) {
                $fail('crop_required_for_variety');
            }

            if (count($errors) > $before) {
                continue;
            }

            $rows[] = [
                'line' => $line,
                'longitude' => (float) $v['longitude'],
                'latitude' => (float) $v['latitude'],
                'tag_code' => $tag !== '' ? $tag : null,
                'row_no' => $numbers['row_no'],
                'position_no' => $numbers['position_no'],
                'status' => $status,
                'planted_at' => $plantedAt,
                ...$crop,
                'notes' => filled($v['notes'] ?? null) ? mb_substr((string) $v['notes'], 0, 2000) : null,
            ];
        }

        return ['rows' => $rows, 'errors' => $errors, 'total' => count($records)];
    }

    /** Status codes and their labels in both languages map to the status. */
    private function statusLookup(): array
    {
        $lookup = [];
        foreach (PlantStatus::cases() as $status) {
            $lookup[$status->value] = $status->value;
            foreach (['ar', 'en'] as $locale) {
                $lookup[mb_strtolower(__(PlantStatus::translationKey().'.'.$status->value, [], $locale))] = $status->value;
            }
        }

        return $lookup;
    }

    private function westernDigits(string $value): string
    {
        return strtr($value, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٫' => '.', '٬' => '',
        ]);
    }
}
