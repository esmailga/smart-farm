<?php

namespace App\Http\Controllers\Billing;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\PaymentSubmission;
use App\Domains\Tenancy\Models\Organization;
use App\Http\Controllers\Controller;
use App\Http\Presenters\InvoicePdf;
use App\Models\User;
use App\Support\Uploads\ImageUploads;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** Invoice PDFs and payment receipts: for the organization's owners and platform admins. */
class BillingFileController extends Controller
{
    public function __construct(private readonly AccessManager $access) {}

    public function invoice(Request $request, string $invoice, InvoicePdf $pdf): Response
    {
        $record = Invoice::query()->withoutGlobalScopes()->whereNull('deleted_at')->findOrFail($invoice);
        $this->authorizeFor($request->user(), $record->organization_id);

        $language = in_array($request->query('lang'), ['ar', 'en'], true) ? $request->query('lang') : app()->getLocale();
        activity('billing')->performedOn($record)->causedBy($request->user())->event('exported')->log('invoice_downloaded');

        return response($pdf->render($record, $language), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$pdf->filename($record, $language).'"',
        ]);
    }

    public function receipt(Request $request, string $payment, ImageUploads $images): Response
    {
        $record = PaymentSubmission::query()->withoutGlobalScopes()->findOrFail($payment);
        $this->authorizeFor($request->user(), $record->organization_id);
        $disk = Storage::disk((string) config('filesystems.default'));
        abort_unless($record->receipt_path && $disk->exists($record->receipt_path), 404);

        return $images->response((string) config('filesystems.default'), $record->receipt_path, cache: false);
    }

    private function authorizeFor(?User $user, string $organizationId): void
    {
        if ($user?->is_platform_admin) {
            return;
        }
        $organization = Organization::query()->findOrFail($organizationId);
        abort_unless($user && $this->access->can($user, $organization, Permission::BillingManage), 403);
    }
}
