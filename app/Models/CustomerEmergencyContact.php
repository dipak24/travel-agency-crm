<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPhoneNumbers;
use Database\Factories\CustomerEmergencyContactFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Who to call if something happens during a trip. A customer with contacts always has exactly one
 * primary: the first contact becomes it, choosing another moves it, deleting it promotes the oldest.
 */
class CustomerEmergencyContact extends Model
{
    /** @use HasFactory<CustomerEmergencyContactFactory> */
    use BelongsToTenant, HasFactory, HasPhoneNumbers;

    protected $fillable = ['tenant_id', 'customer_id', 'full_name', 'relationship', 'mobile_dial_code', 'mobile_number', 'is_primary'];

    protected static function booted(): void
    {
        static::saving(function (CustomerEmergencyContact $contact): void {
            if ($contact->is_primary) {
                $contact->siblings()->where('is_primary', true)->update(['is_primary' => false]);
            } elseif (! $contact->siblings()->where('is_primary', true)->exists()) {
                $contact->is_primary = true;
            }
        });

        static::deleted(function (CustomerEmergencyContact $contact): void {
            if (! $contact->siblings()->where('is_primary', true)->exists()) {
                $contact->siblings()->oldest('id')->first()?->update(['is_primary' => true]);
            }
        });
    }

    public function phonePrefixes(): array
    {
        return ['mobile'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * The same customer's other contacts.
     *
     * @return Builder<CustomerEmergencyContact>
     */
    private function siblings(): Builder
    {
        return static::query()
            ->where('customer_id', $this->customer_id)
            ->when($this->exists, fn (Builder $query): Builder => $query->whereKeyNot($this->getKey()));
    }

    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'mobile_is_verified' => 'boolean'];
    }
}
