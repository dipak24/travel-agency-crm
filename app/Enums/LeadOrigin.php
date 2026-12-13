<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Option list for leads.origin.
 */
enum LeadOrigin: string implements HasLabel
{
    case Manual = 'manual';
    case PublicWebsite = 'public_website';
    case Whatsapp = 'whatsapp';
    case Referral = 'referral';
    case Agent = 'agent';
    case PhoneCall = 'phone_call';
    case Email = 'email';
    case WalkIn = 'walk_in';
    case SocialMedia = 'social_media';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Manual => 'Manual',
            self::PublicWebsite => 'Public website',
            self::Whatsapp => 'WhatsApp',
            self::Referral => 'Referral',
            self::Agent => 'Agent',
            self::PhoneCall => 'Phone call',
            self::Email => 'Email',
            self::WalkIn => 'Walk-in',
            self::SocialMedia => 'Social media',
            self::Other => 'Other',
        };
    }
}
