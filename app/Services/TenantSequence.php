<?php

namespace App\Services;

use App\Models\Tenant;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Per-agency running numbers, kept in a JSON column on the agency's row. The row stays locked
 * while a counter moves, so records created at the same moment can't get the same number.
 */
class TenantSequence
{
    /**
     * @param  string  $column  JSON column on tenants holding the counters.
     * @param  string  $key  Which counter, e.g. the year.
     * @param  ?Closure(int): bool  $isTaken  Numbers it reports as used are skipped.
     */
    public function next(int $tenantId, string $column, string $key, ?Closure $isTaken = null): int
    {
        return DB::transaction(function () use ($tenantId, $column, $key, $isTaken): int {
            $tenant = Tenant::query()
                ->withTrashed()
                ->whereKey($tenantId)
                // "no key update" leaves other rows that reference the agency free to be inserted.
                ->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)
                ->firstOrFail();

            $counters = json_decode((string) $tenant->getRawOriginal($column), true) ?: [];
            $number = ($counters[$key] ?? 0) + 1;

            while ($isTaken !== null && $isTaken($number)) {
                $number++;
            }

            $counters[$key] = $number;

            // Written past the model so issuing a number isn't logged as a change to the agency.
            DB::table('tenants')->where('id', $tenantId)->update([$column => json_encode($counters)]);

            return $number;
        });
    }
}
