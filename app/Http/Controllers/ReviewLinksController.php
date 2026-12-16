<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Scopes\TenantScope;
use App\Models\TenantReviewChannel;
use App\Support\PlanFeatures;
use App\Support\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;

/**
 * The public page a review request links to: one button per review site the agency set up. Every
 * customer sees every site (review sites forbid filtering who is invited), and nothing about the
 * review is recorded here.
 */
class ReviewLinksController extends Controller
{
    public function __invoke(string $token): View
    {
        $bookingModel = Booking::query()->withoutGlobalScope(TenantScope::class)->where('review_token', $token)->firstOrFail();
        $tenant = $bookingModel->tenant;
        abort_unless(PlanFeatures::allows($tenant, PlanFeatures::REVIEWS), 404);

        if ($bookingModel->review_link_opened_at === null) {
            $bookingModel->forceFill(['review_link_opened_at' => now()])->saveQuietly();
        }

        return app(TenantContext::class)->wrap($tenant, fn (): View => view('reviews.show', [
            'tenant' => $tenant,
            'booking' => $bookingModel,
            'channels' => TenantReviewChannel::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(),
            'logoUrl' => filled($tenant->logo) ? Storage::disk('public')->url($tenant->logo) : null,
            'accentColor' => preg_match('/^#[0-9a-fA-F]{3,8}$/', (string) $tenant->primary_color) ? $tenant->primary_color : '#111827',
        ]));
    }
}
