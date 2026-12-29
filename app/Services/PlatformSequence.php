<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The platform's own running numbers, one row per counter. The row stays locked while its counter
 * moves, so records created at the same moment can't get the same number.
 */
class PlatformSequence
{
    /**
     * @param  string  $key  Which counter, e.g. "company-invoices-2026".
     */
    public function next(string $key): int
    {
        return DB::transaction(function () use ($key): int {
            DB::table('platform_sequences')->insertOrIgnore(['key' => $key, 'value' => 0]);

            $number = (int) DB::table('platform_sequences')->where('key', $key)->lockForUpdate()->value('value') + 1;

            DB::table('platform_sequences')->where('key', $key)->update(['value' => $number]);

            return $number;
        });
    }
}
