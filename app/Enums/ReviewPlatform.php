<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ReviewPlatform: string implements HasLabel
{
    case Google = 'google';
    case TripAdvisor = 'tripadvisor';
    case Trustpilot = 'trustpilot';
    case Facebook = 'facebook';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Google => 'Google',
            self::TripAdvisor => 'TripAdvisor',
            self::Trustpilot => 'Trustpilot',
            self::Facebook => 'Facebook',
            self::Other => 'Other',
        };
    }
}
