<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPhoneNumbers;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class InvoiceItem extends Model
{
    use BelongsToTenant, HasPhoneNumbers, LogsActivity;

    protected $fillable = [
        'tenant_id',
        'invoice_id',
        'source',
        'description',
        'qty',
        'unit_price',
        'total',
        'recipient_first_name',
        'recipient_last_name',
        'recipient_email',
        'recipient_mobile_dial_code',
        'recipient_mobile_number',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'recipient_mobile_is_verified' => 'boolean',
            'unit_price' => 'integer',
            'total' => 'integer',
        ];
    }

    public function phonePrefixes(): array
    {
        return ['recipient_mobile'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function giftVoucher(): HasOne
    {
        return $this->hasOne(GiftVoucher::class, 'source_invoice_item_id');
    }

    public function recipientName(): ?string
    {
        return trim("{$this->recipient_first_name} {$this->recipient_last_name}") ?: null;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('invoice_item')
            ->logFillable()
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
