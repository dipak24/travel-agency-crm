<?php

namespace App\Services;

use App\Http\Middleware\ResolvePublicTenant;
use App\Models\PublicLeadPage;
use App\Models\Tenant;
use App\Support\AgencySubdomain;
use App\Support\CorsOrigin;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Decides which browser origins may call the public API for an agency: its own agency address, its
 * verified custom domain, and the website origins the platform admin lists on the tenant. Anything
 * else is refused, so only known sites can submit forms or read the catalogue from a browser.
 */
class PublicApiOrigins
{
    public function __construct(
        private ResolvePublicTenant $tenants,
        private PublicCatalogCache $cache,
    ) {}

    public function allows(Request $request, string $origin): bool
    {
        $origin = Str::lower(trim($origin));

        if ($origin === Str::lower($request->getSchemeAndHttpHost())) {
            return true;
        }

        $tenant = $this->tenants->tenantFor($request);

        return $tenant !== null && in_array($origin, $this->originsFor($tenant), true);
    }

    /**
     * @return list<string>
     */
    public function originsFor(Tenant $tenant): array
    {
        /** @var list<string> */
        return $this->cache->remember($tenant->id, 'allowed-origins', function () use ($tenant): array {
            $page = PublicLeadPage::query()->withoutGlobalScopes()->where('tenant_id', $tenant->id)->first();

            $origins = [Str::lower(AgencySubdomain::rootFor($tenant))];

            if ($page?->hasVerifiedDomain()) {
                $origins[] = 'https://'.Str::lower((string) $page->custom_domain);
            }

            return array_values(array_unique([...$origins, ...CorsOrigin::normaliseAll($tenant->allowed_origins)]));
        });
    }
}
