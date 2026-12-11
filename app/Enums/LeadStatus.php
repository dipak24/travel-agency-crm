<?php

namespace App\Enums;

use App\Support\StatusColor;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Option list for leads.status. The column stays a plain string because existing code compares
 * it against raw values.
 */
enum LeadStatus: string implements HasColor, HasLabel
{
    case New = 'new';
    case Contacted = 'contacted';
    case Negotiating = 'negotiating';
    case Won = 'won';
    case Lost = 'lost';

    /**
     * Finished leads, listed below everything still being worked.
     *
     * @return list<string>
     */
    public static function closedValues(): array
    {
        return [self::Won->value, self::Lost->value];
    }

    public function getLabel(): string
    {
        return $this->name;
    }

    public function getColor(): string
    {
        return StatusColor::for($this);
    }
}
