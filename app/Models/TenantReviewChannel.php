<?php

namespace App\Models;

use App\Enums\ReviewPlatform;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\TenantReviewChannelFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A place the agency asks customers to leave a review (Google Business, TripAdvisor…). Only the
 * link is kept here; the reviews themselves live on those sites.
 */
class TenantReviewChannel extends Model
{
    /** @use HasFactory<TenantReviewChannelFactory> */
    use BelongsToTenant, HasFactory;

    protected $fillable = ['tenant_id', 'platform', 'label', 'url', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return [
            'platform' => ReviewPlatform::class,
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function displayName(): string
    {
        return $this->label ?: $this->platform->getLabel();
    }
}
