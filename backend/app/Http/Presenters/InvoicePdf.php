<?php

namespace App\Http\Presenters;

use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Services\BillingSettings;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Concerns\InvoiceSchema;
use App\Support\Localization\Locales;
use App\Support\Money;
use Illuminate\Support\Traits\Localizable;
use Mpdf\Mpdf;

/** An invoice as a printable PDF in Arabic (right to left) or English. */
class InvoicePdf
{
    use Localizable;

    public function __construct(private readonly BillingSettings $settings) {}

    public function render(Invoice $invoice, string $language): string
    {
        return $this->withLocale($language, function () use ($invoice, $language): string {
            $html = view('pdf.invoice', $this->data($invoice))->render();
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
            $mpdf->SetTitle($this->filename($invoice, $language));
            $mpdf->SetFooter($invoice->number.'||{PAGENO} / {nbpg}');
            $mpdf->WriteHTML($html);

            return $mpdf->Output('', 'S');
        });
    }

    public function filename(Invoice $invoice, string $language): string
    {
        return "{$invoice->number}-{$language}.pdf";
    }

    /** @return array<string, mixed> */
    private function data(Invoice $invoice): array
    {
        $invoice->loadMissing(['lines', 'package']);
        $organization = Organization::query()->find($invoice->organization_id);
        $farm = Farm::query()->withoutGlobalScopes()->withTrashed()->find($invoice->farm_id);

        return [
            'rtl' => app()->getLocale() === 'ar',
            'brand' => __('app.name'),
            'number' => "\u{202A}".$invoice->number."\u{202C}",
            'status' => $invoice->status->getLabel(),
            'organization' => $organization?->name,
            'farm' => $farm?->name,
            'issued' => $invoice->issued_at->translatedFormat('j F Y'),
            'kind' => $invoice->kind->getLabel(),
            'package' => $invoice->package?->name,
            'addons' => Addon::withTrashed()->whereIn('id', $invoice->addon_ids ?? [])->orderBy('sort')->get()->map->name->implode(Locales::listSeparator()) ?: '—',
            'cycle' => $invoice->billing_cycle->getLabel(),
            'period' => InvoiceSchema::period($invoice),
            'lines' => $invoice->lines->map(fn ($line) => ['label' => $line->label(), 'amount' => Money::format($line->amount)])->all(),
            'subtotal' => Money::format($invoice->subtotal),
            'discount' => (float) $invoice->discount > 0 ? Money::format(-1 * (float) $invoice->discount) : null,
            'total' => Money::format($invoice->total),
            'paid' => Money::format($invoice->amount_paid),
            'balance' => Money::format($invoice->balance()),
            'paid_at' => $invoice->paid_at?->translatedFormat('j F Y'),
            'instructions' => $this->settings->paymentInstructionsIn(),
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
