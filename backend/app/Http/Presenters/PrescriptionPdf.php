<?php

namespace App\Http\Presenters;

use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Enums\ApplicationStatus;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\Prescription;
use App\Domains\Health\Services\KnowledgeBase;
use App\Domains\Tenancy\Models\Organization;
use Illuminate\Support\Traits\Localizable;
use Mpdf\Mpdf;

/**
 * The signed prescription as a printable PDF, in Arabic (right to left) or English,
 * whatever the language of the screen it was opened from.
 */
class PrescriptionPdf
{
    use Localizable;

    public function __construct(
        private readonly KnowledgeBase $knowledge,
        private readonly CropCatalogue $crops,
    ) {}

    public function render(Prescription $prescription, HealthCase $case, Farm $farm, string $language): string
    {
        return $this->withLocale($language, function () use ($prescription, $case, $farm, $language): string {
            $html = view('pdf.prescription', $this->data($prescription, $case, $farm))->render();
            $mpdf = new Mpdf([
                'mode' => 'utf-8',
                'format' => 'A4',
                'margin_top' => 14, 'margin_bottom' => 16, 'margin_left' => 14, 'margin_right' => 14,
                'tempDir' => $this->tempDir(),
                'autoScriptToLang' => true,
                'autoLangToFont' => true,
                'default_font' => 'dejavusans',
            ]);
            $mpdf->SetDirectionality($language === 'ar' ? 'rtl' : 'ltr');
            $mpdf->SetTitle($this->filename($prescription, $case, $language));
            $mpdf->SetFooter(__('web.prescription_pdf.footer', ['reference' => $prescription->reference($case)]).'||{PAGENO} / {nbpg}');
            $mpdf->WriteHTML($html);

            return $mpdf->Output('', 'S');
        });
    }

    public function filename(Prescription $prescription, HealthCase $case, string $language): string
    {
        return "prescription-{$case->number}-v{$prescription->version}-{$language}.pdf";
    }

    /** @return array<string, mixed> */
    private function data(Prescription $prescription, HealthCase $case, Farm $farm): array
    {
        $timezone = $farm->timezone ?: (string) config('app.timezone');
        $prescription->loadMissing(['lines', 'applicationRuns', 'diagnosis']);
        $crop = $case->crop_id ? $this->crops->byId($case->organization_id)->get($case->crop_id) : null;
        $plants = $case->plants()->count();

        return [
            'rtl' => app()->getLocale() === 'ar',
            'organization' => Organization::query()->find($case->organization_id)?->name,
            'farm' => $farm->name,
            // Kept left to right inside Arabic text ("#12 · v2").
            'reference' => "\u{202A}".$prescription->reference($case)."\u{202C}",
            'status' => $prescription->status->getLabel(),
            'place' => collect([$case->landUnit?->name, $plants > 0 ? __('fields.plants_count', ['count' => $plants]) : null])->filter()->implode(' · ') ?: '—',
            'crop' => $crop['name'] ?? '—',
            'diagnosis' => $prescription->diagnosis
                ? $this->knowledge->conditionName($prescription->diagnosis->health_condition_id, $case->organization_id).' ('.$prescription->diagnosis->status->getLabel().')'
                : '—',
            'lines' => $prescription->lines,
            'schedule' => $prescription->applicationRuns->where('status', '!=', ApplicationStatus::Cancelled)
                ->map(fn ($run) => __('fields.application_n', ['n' => $run->sequence, 'date' => $run->due_on->translatedFormat('j M Y')]))->values()->all()
                ?: array_map(fn ($date) => $date->translatedFormat('j M Y'), $prescription->schedule()),
            'follow_up_days' => $prescription->follow_up_days,
            'instructions' => $prescription->instructions,
            'safety_notes' => $prescription->safety_notes,
            'phi_days' => $prescription->lines->max('phi_days'),
            'rei_hours' => $prescription->lines->max('rei_hours'),
            'signed_name' => $prescription->signed_name,
            'signed_at' => $prescription->signed_at?->timezone($timezone)->translatedFormat('j M Y H:i'),
        ];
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
