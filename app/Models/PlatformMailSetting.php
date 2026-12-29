<?php

namespace App\Models;

use App\Contracts\PlatformAudited;
use App\Models\Concerns\LogsPlatformActivity;
use Illuminate\Database\Eloquent\Model;

/**
 * A single platform-wide row (Super Admin only) — the default outgoing mailer used for
 * platform-level email and as the fallback for any tenant that hasn't configured its own
 * SMTP settings via TenantMailSetting. Entirely separate storage from the per-tenant table,
 * even though App\Services\Mail\TenantMailer falls back to this one when a tenant has none.
 */
class PlatformMailSetting extends Model implements PlatformAudited
{
    use LogsPlatformActivity;

    protected $fillable = [
        'enabled',
        'from_name',
        'from_address',
        'credentials',
        'header_style',
        'email_header',
        'email_footer',
        'social_links',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'credentials' => 'encrypted:array',
            'social_links' => 'array',
        ];
    }
}
