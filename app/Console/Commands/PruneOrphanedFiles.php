<?php

namespace App\Console\Commands;

use App\Support\StoredFiles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

#[Signature('files:prune-orphans {--delete : Delete the files instead of only listing them}')]
#[Description('List or delete uploaded files that no record refers to')]
class PruneOrphanedFiles extends Command
{
    public function handle(): int
    {
        $delete = (bool) $this->option('delete');
        // A newer file may belong to a form that has not been saved yet.
        $cutoff = now()->subDay()->getTimestamp();
        $count = 0;

        foreach (StoredFiles::DIRECTORIES as $disk => $directories) {
            $storage = Storage::disk($disk);

            foreach ($directories as $directory) {
                foreach ($storage->allFiles($directory) as $path) {
                    if ($storage->lastModified($path) > $cutoff || StoredFiles::isReferenced($disk, $path)) {
                        continue;
                    }

                    if ($delete) {
                        $storage->delete($path);
                    }

                    $this->line("{$disk}: {$path}");
                    $count++;
                }
            }
        }

        $this->info($delete ? "Deleted {$count} orphaned file(s)." : "{$count} orphaned file(s). Run again with --delete to remove them.");

        return self::SUCCESS;
    }
}
