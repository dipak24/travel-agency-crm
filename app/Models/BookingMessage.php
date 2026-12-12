<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One message in a booking's conversation between the customer and the agency. It is a permanent
 * record: the text and sender can't be changed or removed; only its request status and when it
 * was read move on.
 */
class BookingMessage extends Model
{
    use BelongsToTenant;

    public const FROM_CUSTOMER = 'customer';

    public const FROM_STAFF = 'staff';

    public const TYPES = [
        'message' => 'Message',
        'general' => 'General request',
        'change' => 'Change request',
        'cancellation' => 'Cancellation request',
        'addon' => 'Add-on request',
    ];

    public const STATUSES = [
        'pending' => 'Pending',
        'reviewed' => 'Reviewed',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
    ];

    public const MAX_LENGTH = 2000;

    protected $fillable = [
        'tenant_id',
        'booking_id',
        'sender_type',
        'sender_id',
        'sender_name',
        'body',
        'type',
        'status',
        'booking_addon_id',
        'read_by_staff_at',
        'read_by_customer_at',
    ];

    protected function casts(): array
    {
        return [
            'read_by_staff_at' => 'datetime',
            'read_by_customer_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $message): void {
            if ($message->isDirty(['booking_id', 'sender_type', 'sender_id', 'sender_name', 'body', 'type'])) {
                throw new LogicException('A sent message cannot be changed.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('A sent message cannot be removed.');
        });
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeUnreadByStaff(Builder $query): void
    {
        $query->where('sender_type', self::FROM_CUSTOMER)->whereNull('read_by_staff_at');
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeUnreadByCustomer(Builder $query): void
    {
        $query->where('sender_type', self::FROM_STAFF)->whereNull('read_by_customer_at');
    }
}
