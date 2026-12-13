<?php

namespace App\Services;

use App\Models\Package;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Package codes like "EBC-1": the name's initials plus a number counted per agency. The database ID
 * is not used because it is shared by all agencies and would reveal platform-wide record counts.
 */
class PackageCodeGenerator
{
    /**
     * Locks the agency row while its counter moves, so packages created at the same moment cannot
     * get the same number. Numbers of deleted packages are not handed out again.
     */
    public function generate(int $tenantId, string $name): string
    {
        $initials = $this->initials($name);

        return DB::transaction(function () use ($tenantId, $initials): string {
            $number = (int) DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->value('last_package_number');

            do {
                $code = $initials.'-'.++$number;
            } while (Package::query()->withoutGlobalScopes()->where('tenant_id', $tenantId)->where('package_code', $code)->exists());

            DB::table('tenants')->where('id', $tenantId)->update(['last_package_number' => $number]);

            return $code;
        });
    }

    /**
     * The first letters of the first three words that start with one: "Everest Base Camp Trek" -> "EBC".
     */
    private function initials(string $name): string
    {
        $words = preg_split("/[^A-Za-z0-9']+/", Str::ascii($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $initials = collect($words)
            ->filter(fn (string $word): bool => ctype_alpha($word[0]))
            ->map(fn (string $word): string => strtoupper($word[0]))
            ->implode('');

        return substr($initials, 0, 3) ?: 'PKG';
    }
}
