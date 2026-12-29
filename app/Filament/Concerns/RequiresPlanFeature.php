<?php

namespace App\Filament\Concerns;

use App\Http\Middleware\EnsurePlanFeature;
use App\Support\PlanFeatures;
use Filament\Panel;
use Illuminate\Support\Arr;

/**
 * For a staff panel or portal Resource/Page belonging to a module a subscription plan can switch
 * off: hides it from navigation, and direct URLs answer 403 with the plan message. The using class
 * declares `planFeature()` returning a PlanFeatures constant. A class with its own canAccess() must
 * check the plan there too.
 */
trait RequiresPlanFeature
{
    abstract protected static function planFeature(): string;

    public static function canAccess(): bool
    {
        return PlanFeatures::allowsCurrentTenant(static::planFeature()) && parent::canAccess();
    }

    /**
     * @return array<string>
     */
    public static function getRouteMiddleware(Panel $panel): string|array
    {
        return [...Arr::wrap(parent::getRouteMiddleware($panel)), EnsurePlanFeature::class.':'.static::planFeature()];
    }
}
