<?php

namespace App\Http\Middleware;

use App\Support\PlanFeatures;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 403s a page or endpoint whose module the agency's subscription plan switches off. Runs after the
 * agency has been resolved (ResolveTenant or ResolvePublicTenant).
 */
class EnsurePlanFeature
{
    public function __construct(private TenantContext $tenantContext) {}

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        $tenant = $this->tenantContext->get() ?? (auth('tenant')->user() ?? auth('customer')->user())?->tenant;

        abort_unless(PlanFeatures::allows($tenant, $feature), Response::HTTP_FORBIDDEN, PlanFeatures::message($feature));

        return $next($request);
    }
}
