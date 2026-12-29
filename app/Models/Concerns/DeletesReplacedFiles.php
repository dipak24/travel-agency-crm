<?php

namespace App\Models\Concerns;

use App\Support\StoredFiles;
use Illuminate\Database\Eloquent\Model;

/**
 * Deletes a model's uploaded files when they are replaced or cleared, and when the record is
 * permanently deleted (a soft delete keeps them, so the record can be restored).
 */
trait DeletesReplacedFiles
{
    /**
     * @return array<string, string> column => disk
     */
    abstract public static function fileColumns(): array;

    protected static function bootDeletesReplacedFiles(): void
    {
        static::updated(function (Model $model): void {
            foreach (static::fileColumns() as $column => $disk) {
                if ($model->wasChanged($column)) {
                    StoredFiles::delete($disk, $model->getRawOriginal($column));
                }
            }
        });

        static::deleted(function (Model $model): void {
            if (method_exists($model, 'isForceDeleting') && ! $model->isForceDeleting()) {
                return;
            }

            foreach (static::fileColumns() as $column => $disk) {
                StoredFiles::delete($disk, $model->getRawOriginal($column));
            }
        });
    }
}
