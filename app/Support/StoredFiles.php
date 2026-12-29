<?php

namespace App\Support;

use App\Models\BookingDocument;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Removes uploaded files that no record points to any more. Every model holding an upload is listed
 * here and uses App\Models\Concerns\DeletesReplacedFiles.
 */
class StoredFiles
{
    public const MODELS = [Company::class, Tenant::class, Customer::class, BookingDocument::class];

    /**
     * The upload directories the app writes to, per disk.
     */
    public const DIRECTORIES = [
        'public' => ['company-logos', 'tenant-logos', 'tenant-favicons', 'customer-avatars'],
        'local' => ['booking-documents'],
    ];

    /**
     * Deletes the file once the surrounding transaction has committed, unless a record still uses
     * it. A missing file is not an error.
     */
    public static function delete(string $disk, ?string $path): void
    {
        if (blank($path)) {
            return;
        }

        DB::afterCommit(function () use ($disk, $path): void {
            if (! static::isReferenced($disk, $path)) {
                Storage::disk($disk)->delete($path);
            }
        });
    }

    public static function isReferenced(string $disk, string $path): bool
    {
        foreach (self::MODELS as $model) {
            foreach ($model::fileColumns() as $column => $columnDisk) {
                // Without scopes: other tenants' and soft-deleted records keep their files too.
                if ($columnDisk === $disk && $model::query()->withoutGlobalScopes()->where($column, $path)->exists()) {
                    return true;
                }
            }
        }

        return false;
    }
}
