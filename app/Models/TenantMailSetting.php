<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantMailSetting extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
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

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
