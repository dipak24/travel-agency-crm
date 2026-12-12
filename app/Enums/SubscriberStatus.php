<?php

namespace App\Enums;

use App\Support\StatusColor;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum SubscriberStatus: string implements HasColor, HasLabel
{
    case Active = 'active';
    case Unsubscribed = 'unsubscribed';
    case Inactive = 'inactive';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }

    public function getColor(): string
    {
        return StatusColor::for($this);
    }
}
