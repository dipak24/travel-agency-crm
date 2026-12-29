<?php

namespace App\Models;

use App\Contracts\PlatformAudited;
use App\Models\Concerns\LogsPlatformActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyInvoiceItem extends Model implements PlatformAudited
{
    use LogsPlatformActivity;

    protected static function booted(): void
    {
        static::saving(function (self $item): void {
            if (blank($item->total)) {
                $item->total = $item->qty * $item->unit_price;
            }
        });
    }

    protected $fillable = [
        'company_invoice_id',
        'type',
        'description',
        'qty',
        'unit_price',
        'total',
        'period_start',
        'period_end',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'unit_price' => 'integer',
            'total' => 'integer',
            'period_start' => 'date',
            'period_end' => 'date',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(CompanyInvoice::class, 'company_invoice_id');
    }
}
