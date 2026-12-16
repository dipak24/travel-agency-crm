<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Support\PlanFeatures;
use App\Support\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;

/**
 * The public, no-login page listing an agency's manual payment details, reachable only through a
 * signed link staff copy or email (App\Services\ManualPaymentLinks).
 */
class PaymentDetailsController extends Controller
{
    public function __invoke(Tenant $tenant, ?int $invoice = null): View
    {
        abort_unless(PlanFeatures::allows($tenant, PlanFeatures::MANUAL_PAYMENTS), 404);

        return app(TenantContext::class)->wrap($tenant, function () use ($tenant, $invoice): View {
            $invoiceModel = $invoice === null ? null : Invoice::query()
                ->whereNotIn('status', ['draft', 'cancelled'])
                ->findOrFail($invoice);

            return view('payments.details', [
                'tenant' => $tenant,
                'invoice' => $invoiceModel,
                'balanceDue' => $invoiceModel?->balanceDue(),
                'methods' => TenantPaymentMethod::query()->shownToCustomers($invoiceModel?->currency)->get(),
                'logoUrl' => filled($tenant->logo) ? Storage::disk('public')->url($tenant->logo) : null,
                'accentColor' => preg_match('/^#[0-9a-fA-F]{3,8}$/', (string) $tenant->primary_color) ? $tenant->primary_color : '#111827',
            ]);
        });
    }
}
