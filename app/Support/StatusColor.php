<?php

namespace App\Support;

use BackedEnum;

/**
 * The single status → badge color map for every panel. "primary" is the agency's own brand color
 * (see App\Filament\AgencyBranding); the rest carry the same meaning everywhere.
 */
class StatusColor
{
    /**
     * @var array<string, list<string>>
     */
    private const MAP = [
        'info' => ['new', 'issued', 'ongoing', 'scheduled', 'demo_scheduled', 'queued', 'sending', 'notified', 'received', 'unredeemed', 'uploaded'],
        'primary' => ['contacted'],
        'warning' => ['pending', 'waiting', 'negotiating', 'partially_paid', 'partially_redeemed', 'past_due', 'refunded', 'full', 'requested', 'trial', 'trialing'],
        'success' => ['won', 'confirmed', 'completed', 'paid', 'active', 'approved', 'published', 'converted', 'sent', 'opened', 'open', 'verified', 'redeemed', 'booked'],
        'danger' => ['lost', 'cancelled', 'overdue', 'failed', 'declined', 'rejected', 'suspended'],
        'gray' => ['draft', 'not_sent', 'skipped', 'unsubscribed', 'inactive', 'archived', 'expired', 'voided', 'closed', 'removed'],
    ];

    public static function for(BackedEnum|string|null $status): string
    {
        $status = $status instanceof BackedEnum ? (string) $status->value : $status;

        foreach (self::MAP as $color => $statuses) {
            if (in_array($status, $statuses, true)) {
                return $color;
            }
        }

        return 'gray';
    }
}
