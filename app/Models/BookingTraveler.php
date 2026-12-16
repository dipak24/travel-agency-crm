<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPhoneNumbers;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class BookingTraveler extends Model
{
    use BelongsToTenant, HasPhoneNumbers, LogsActivity;

    protected $fillable = [
        'tenant_id',
        'booking_id',
        'name',
        'email',
        'mobile_dial_code',
        'mobile_number',
        'passport_no',
        'dob',
        'nationality_id',
        'address',
    ];

    protected $hidden = [
        'passport_no',
    ];

    protected function casts(): array
    {
        return [
            'dob' => 'date',
            'passport_no' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        // Through Eloquent, so their files are removed: the database cascade would leave them.
        static::deleting(function (self $traveler): void {
            $traveler->documents()->withoutGlobalScopes()->get()->each->delete();
        });
    }

    public function phonePrefixes(): array
    {
        return ['mobile'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function nationality(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'nationality_id');
    }

    /**
     * Documents uploaded for this traveller specifically (passport, visa, …), as opposed to the
     * booking-level documents that have no traveller.
     */
    public function documents(): HasMany
    {
        return $this->hasMany(BookingDocument::class);
    }

    /**
     * The files for each document this traveller needs, plus any optional one already uploaded.
     * Booking-wide "Other" files are not part of it.
     *
     * @param  list<string>  $requiredTypes
     * @return array<string, Collection<int, BookingDocument>>
     */
    public function documentChecklist(array $requiredTypes): array
    {
        $types = array_unique([...array_diff($requiredTypes, ['other']), ...$this->documents->pluck('doc_type')->all()]);

        return collect($types)
            ->mapWithKeys(fn (string $type): array => [$type => $this->documents->where('doc_type', $type)->values()])
            ->all();
    }

    /**
     * Worked out from the files, never set by hand: any rejected document first, then anything
     * missing, then anything awaiting review.
     */
    protected function documentStatus(): Attribute
    {
        return Attribute::get(function (): string {
            $statuses = array_map(
                fn (Collection $documents): string => BookingDocument::statusOf($documents),
                $this->documentChecklist($this->booking?->requiredDocumentTypes() ?? []),
            );

            foreach ([BookingDocument::STATUS_REJECTED, 'pending', BookingDocument::STATUS_UPLOADED] as $status) {
                if (in_array($status, $statuses, true)) {
                    return $status;
                }
            }

            return $statuses === [] ? 'pending' : BookingDocument::STATUS_VERIFIED;
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('booking_traveler')
            ->logFillable()
            ->logExcept(['passport_no'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
