<?php

namespace App\Http\Presenters;

use App\Domains\Analytics\Support\ReportTable;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Mpdf\Mpdf;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;

/** An analysis as a PDF or an Excel file, in the current language. */
class AnalyticsExport
{
    public function pdf(ReportTable $table, Farm $farm): string
    {
        $organization = Organization::query()->find($farm->organization_id);
        $rtl = app()->getLocale() === 'ar';
        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => count($table->columns) > 6 ? 'A4-L' : 'A4',
            'margin_top' => 14, 'margin_bottom' => 16, 'margin_left' => 12, 'margin_right' => 12,
            'tempDir' => $this->tempDir(),
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'default_font' => 'dejavusans',
        ]);
        $mpdf->SetDirectionality($rtl ? 'rtl' : 'ltr');
        $mpdf->SetTitle($table->title);
        $mpdf->SetFooter('||{PAGENO} / {nbpg}');
        $mpdf->WriteHTML(view('pdf.analytics', [
            'rtl' => $rtl,
            'table' => $table,
            'organization' => $organization?->name,
            'farm' => $farm->name,
            'made' => now($farm->timezone ?: config('app.timezone'))->translatedFormat('j M Y'),
            'currency' => __('billing.currencies.'.($organization?->currency ?? 'YER')),
            'format' => fn (mixed $value, string $type) => match (true) {
                $value === null => '—',
                is_string($value) => $value,
                $type === 'percent' => ($value > 0 ? '+' : '').Number::format($value, maxPrecision: 1, locale: 'en').'%',
                $type === 'money' && abs($value) >= 1000 => Number::format($value, maxPrecision: 0, locale: 'en'),
                default => Number::format($value, maxPrecision: 2, locale: 'en'),
            },
        ])->render());

        return $mpdf->Output('', 'S');
    }

    public function excel(ReportTable $table, Farm $farm): string
    {
        $path = tempnam(sys_get_temp_dir(), 'analytics');
        $writer = new Writer;
        $writer->openToFile($path);
        $sheet = $writer->getCurrentSheet();
        // Excel allows 31 characters and none of \ / ? * : [ ] in a sheet's name.
        $sheet->setName(trim(mb_substr(preg_replace('#[\\\\/?*:\[\]\']#u', ' ', $table->title), 0, 31)) ?: 'Report');
        $sheet->setSheetView((new SheetView)->setRightToLeft(app()->getLocale() === 'ar')->setFreezeRow(2));
        $sheet->setColumnWidthForRange(20, 1, max(1, count($table->columns)));
        $currency = __('billing.currencies.'.(Organization::query()->find($farm->organization_id)?->currency ?? 'YER'));

        $bold = (new Style)->setFontBold();
        $writer->addRow(new Row(array_map(fn (array $c) => new StringCell($c['label'].($c['type'] === 'money' ? " ({$currency})" : ''), $bold), $table->columns)));
        foreach ($table->rows as $row) {
            // Text cells stay text, so a name that starts with "=" is never run as a formula.
            $writer->addRow(new Row(array_map(fn (mixed $v) => match (true) {
                $v === null => new EmptyCell(null, null),
                is_string($v) => new StringCell($v, null),
                default => new NumericCell($v, null),
            }, $row)));
        }
        if ($table->notes !== []) {
            $writer->addRow(new Row([new EmptyCell(null, null)]));
            foreach ($table->notes as $note) {
                $writer->addRow(new Row([new StringCell($note, null)]));
            }
        }
        $writer->close();
        $content = (string) file_get_contents($path);
        unlink($path);

        return $content;
    }

    public static function filename(ReportTable $table, string $extension): string
    {
        return (Str::limit(trim(preg_replace('#[^\p{L}\p{N}]+#u', '-', $table->title), '-'), 80, '') ?: 'report').'-'.now()->toDateString().'.'.$extension;
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/cache/mpdf');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        return $dir;
    }
}
