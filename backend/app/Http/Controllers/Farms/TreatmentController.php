<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Enums\ApplicationStatus;
use App\Domains\Health\Enums\PrescriptionStatus;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\Prescription;
use App\Domains\Health\Models\PrescriptionApplication;
use App\Domains\Health\Models\PrescriptionLine;
use App\Domains\Health\Services\Prescriptions;
use App\Domains\Inventory\Models\Warehouse;
use App\Filament\Concerns\InventorySchema;
use App\Http\Controllers\Controller;
use App\Http\Presenters\PrescriptionPdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The prescription in the field: the worker opens an application from its task, sees the
 * products and doses, and records what was used; the signed prescription as a PDF.
 */
class TreatmentController extends Controller
{
    public function show(Request $request, Farm $farm, PrescriptionApplication $application): Response
    {
        [$prescription, $case] = $this->load($farm, $application);
        Gate::authorize('view', $case);
        $lines = $prescription->lines()->with('item')->get();
        $runs = $prescription->applicationRuns()->where('status', '!=', ApplicationStatus::Cancelled->value)->count();
        $timezone = $farm->timezone ?: (string) config('app.timezone');

        return Inertia::render('Treatments/Apply', [
            'farm' => ['id' => $farm->id, 'name' => $farm->name, 'map_url' => route('farms.map', $farm)],
            'case' => ['reference' => $case->reference(), 'url' => route('farms.cases.show', [$farm, $case->id])],
            'prescription' => [
                'reference' => $prescription->reference($case),
                'signed_on' => $prescription->signedOn($farm),
                'signed' => $prescription->signed_at
                    ? __('web.treatment.signed_by', ['name' => $prescription->signed_name, 'time' => $prescription->signed_at->timezone($timezone)->translatedFormat('j M Y H:i')])
                    : null,
                'instructions' => $prescription->instructions,
                'safety_notes' => $prescription->safety_notes,
                'pdf_url' => route('farms.prescriptions.pdf', [$farm, $prescription->id, 'language' => app()->getLocale()]),
                'phi_days' => $lines->max('phi_days'),
                'rei_hours' => $lines->max('rei_hours'),
            ],
            'application' => [
                'id' => $application->id,
                'sequence' => $application->sequence,
                'of' => $runs,
                'due_on' => $application->due_on->toDateString(),
                'status' => $application->status->value,
                'status_label' => $application->status->getLabel(),
                'applied' => $application->applied_at
                    ? __('web.treatment.applied_by', ['name' => $application->recorder?->name ?? '—', 'time' => $application->applied_at->timezone($timezone)->translatedFormat('j M Y H:i')])
                    : null,
                'used' => $application->items()->with('line')->get()->map(fn ($i) => [
                    'name' => $i->line?->name, 'quantity' => InventorySchema::quantity($i->quantity, $i->unit),
                ])->all(),
            ],
            'lines' => $lines->map(fn (PrescriptionLine $line) => [
                'id' => $line->id,
                'name' => $line->name,
                'active_ingredient' => $line->active_ingredient,
                'dose' => $line->doseLabel(),
                'method' => $line->method?->getLabel(),
                'notes' => $line->notes,
                'stocked' => $line->item_id !== null,
                'unit' => $line->item?->default_unit,
                'units' => collect(InventorySchema::units($line->item?->dimension?->value))->map(fn ($label, $code) => ['value' => $code, 'label' => $label])->values()->all(),
            ])->all(),
            'warehouses' => Warehouse::query()->forFarm($farm->id)->where('is_active', true)->orderBy('name')->get()
                ->map(fn (Warehouse $w) => ['value' => $w->id, 'label' => $w->name])->all(),
            'can_record' => $application->status === ApplicationStatus::Pending && $prescription->status === PrescriptionStatus::Signed
                && Gate::allows('apply', $case),
            'urls' => ['store' => route('farms.treatments.store', [$farm, $application->id])],
        ]);
    }

    public function store(Request $request, Farm $farm, PrescriptionApplication $application, Prescriptions $prescriptions): RedirectResponse
    {
        [, $case] = $this->load($farm, $application);
        Gate::authorize('apply', $case);
        $data = $request->validate([
            'applied_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$farm->today()->toDateString()],
            'warehouse_id' => ['nullable', 'uuid'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['nullable', 'array', 'max:50'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
            'items.*.unit' => ['nullable', 'string', 'max:16'],
        ]);
        $prescriptions->record($application, $request->user(), $data);

        return redirect()->route('farms.treatments.show', [$farm, $application->id]);
    }

    public function pdf(Request $request, Farm $farm, Prescription $prescription, PrescriptionPdf $pdf): \Symfony\Component\HttpFoundation\Response
    {
        abort_unless($prescription->farm_id === $farm->id && $prescription->signed_at !== null, 404);
        $case = HealthCase::query()->findOrFail($prescription->health_case_id);
        Gate::authorize('view', $case);
        $language = $request->validate(['language' => ['nullable', Rule::in(['ar', 'en'])]])['language'] ?? app()->getLocale();

        return response($pdf->render($prescription, $case, $farm, $language), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$pdf->filename($prescription, $case, $language).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return array{0: Prescription, 1: HealthCase} */
    private function load(Farm $farm, PrescriptionApplication $application): array
    {
        $prescription = Prescription::query()->findOrFail($application->prescription_id);
        abort_unless($prescription->farm_id === $farm->id, 404);

        return [$prescription, HealthCase::query()->findOrFail($prescription->health_case_id)];
    }
}
