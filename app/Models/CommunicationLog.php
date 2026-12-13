<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

/**
 * One email the app sent or failed to send (written by App\Services\Mail\TenantMailer). Not
 * BelongsToTenant, since platform mail has no tenant — panel queries scope with forTenant().
 * "Sent" means the mail server accepted it; later bounces aren't known.
 */
class CommunicationLog extends Model
{
    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SENDING = 'sending';

    public const TYPE_CAMPAIGN = 'campaign_email';

    protected $fillable = [
        'tenant_id', 'recipient_email', 'recipient_name', 'type', 'subject', 'body_html',
        'status', 'error', 'related_type', 'related_id', 'attempts', 'sent_at',
    ];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'attempts' => 'integer'];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeForTenant(Builder $query, int $tenantId): void
    {
        $query->where('tenant_id', $tenantId);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function related(): MorphTo
    {
        return $this->morphTo();
    }

    public static function typeLabel(string $type): string
    {
        return Str::headline($type);
    }

    public function isResendable(): bool
    {
        return $this->status === self::STATUS_FAILED && filled($this->body_html);
    }
}
