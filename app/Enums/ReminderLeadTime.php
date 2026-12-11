<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The only lead times staff can pick for an occasion reminder.
 */
enum ReminderLeadTime: int implements HasLabel
{
    case TwoDays = 2;
    case SevenDays = 7;
    case TenDays = 10;
    case FifteenDays = 15;

    public function getLabel(): string
    {
        return "{$this->value} days before";
    }
}
