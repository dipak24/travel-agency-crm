<?php

namespace App\Models\Concerns;

use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Activity logging for platform-managed records (see App\Contracts\PlatformAudited). Secret
 * attributes are never written to the log; changing one still leaves an entry saying so.
 */
trait LogsPlatformActivity
{
    use LogsActivity;

    protected static function bootLogsPlatformActivity(): void
    {
        static::updated(function (self $model): void {
            $changed = array_values(array_filter($model->secretAttributes(), fn (string $attribute): bool => $model->wasChanged($attribute) && $attribute !== 'remember_token'));

            if ($changed !== []) {
                activity('platform')
                    ->performedOn($model)
                    ->event('updated')
                    ->log('Changed '.implode(', ', $changed));
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('platform')
            ->logFillable()
            ->logExcept($this->secretAttributes())
            ->logOnlyDirty()
            ->dontLogIfAttributesChangedOnly(['remember_token', 'updated_at', ...$this->secretAttributes()])
            ->dontLogEmptyChanges();
    }

    /**
     * @return list<string>
     */
    public function secretAttributes(): array
    {
        return ['password', 'remember_token', 'credentials'];
    }
}
