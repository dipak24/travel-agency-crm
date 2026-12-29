<?php

namespace App\Filament\Tenant\Resources\BookingResource\Schemas;

use App\Enums\PricingUnit;
use App\Filament\Forms\Components\MoneyInput;
use App\Filament\Tenant\Resources\BookingResource;
use App\Filament\Tenant\Resources\BookingResource\BookingFormState;
use App\Models\Service;
use App\Support\Money;
use App\Support\PlanFeatures;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * Extra services on the booking.
 */
class AddonsTab
{
    /**
     * @return array<int, Component>
     */
    public static function components(): array
    {
        return [static::addonsSection()];
    }

    /**
     * Add-ons as a table: a service from the services list (the package's own are listed first, at
     * the package price) or a custom add-on typed in for this booking. Staff-added add-ons are
     * approved by default and count toward the total straight away; a customer's portal request
     * only counts once it is approved here.
     */
    private static function addonsSection(): Section
    {
        $linePrice = fn (Get $get, Set $set) => $set('price', round(((float) $get('unit_price')) * max(1, (int) $get('quantity')), 2));
        // The name follows the chosen service and the line total is never taken from the browser.
        $prepareAddon = fn (array $data): array => [
            ...$data,
            'price' => (int) ($data['unit_price'] ?? 0) * max(1, (int) ($data['quantity'] ?? 1)),
            'name' => filled($data['service_id'] ?? null)
                ? (Service::query()->whereKey($data['service_id'])->value('name') ?? $data['name'])
                : $data['name'],
        ];

        return Section::make('Add-ons')
            ->description('Extra services for this booking. Pick from your services (the package\'s own are listed first, at the package price), or leave "Custom service" to type your own add-on.')
            ->schema([
                Repeater::make('addons')
                    ->relationship('addons')
                    ->hiddenLabel()
                    ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => [
                        ...$prepareAddon($data),
                        'added_by' => optional(auth('tenant')->user())->email ?? 'staff',
                    ])
                    ->mutateRelationshipDataBeforeSaveUsing($prepareAddon)
                    ->table([
                        TableColumn::make('Service')->width('240px'),
                        TableColumn::make('Name')->markAsRequired(),
                        TableColumn::make('Qty')->width('90px'),
                        TableColumn::make('Unit price')->width('160px'),
                        TableColumn::make('Line total')->width('160px'),
                        TableColumn::make('Status')->width('150px'),
                    ])
                    ->schema([
                        Select::make('service_id')
                            ->hiddenLabel()
                            ->options(fn (Get $get): array => PlanFeatures::allowsCurrentTenant(PlanFeatures::SERVICES)
                                ? BookingResource::serviceOptions($get('../../package_id'))
                                // Without Services, an existing line keeps its service but none can be picked.
                                : Service::query()->whereKey($get('service_id'))->pluck('name', 'id')->all())
                            ->searchable()
                            ->placeholder('Custom service')
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set, $state) use ($linePrice): void {
                                $service = filled($state) ? Service::query()->find($state) : null;

                                if ($service !== null) {
                                    $packageId = $get('../../package_id');
                                    $set('name', $service->name);
                                    $set('unit_price', Money::toDecimal($service->unitPriceFor(filled($packageId) ? (int) $packageId : null)));
                                    $linePrice($get, $set);
                                }
                            }),
                        TextInput::make('name')
                            ->hiddenLabel()
                            ->placeholder('Describe the add-on')
                            ->required()
                            ->maxLength(255)
                            ->readOnly(fn (Get $get): bool => filled($get('service_id'))),
                        TextInput::make('quantity')->hiddenLabel()->numeric()->integer()->minValue(1)->default(1)->required()
                            ->live(onBlur: true)
                            ->afterStateUpdated($linePrice),
                        MoneyInput::make('unit_price')->hiddenLabel()->minValue(0)->default(0)
                            ->live(onBlur: true)
                            ->afterStateUpdated($linePrice),
                        MoneyInput::make('price')->hiddenLabel()->minValue(0)->readOnly(),
                        Select::make('status')->hiddenLabel()->options([
                            'requested' => 'Requested',
                            'approved' => 'Approved',
                            'rejected' => 'Rejected',
                            'booked' => 'Booked',
                            'cancelled' => 'Cancelled',
                        ])->default('approved')->selectablePlaceholder(false)->required()->live(),
                    ])
                    ->addActionLabel('Add add-on')
                    ->reorderable(false)
                    ->defaultItems(0)
                    ->columnSpanFull(),
                TextEntry::make('addons_pax_mismatch')
                    ->label('Check quantities')
                    ->state(fn (Get $get): ?string => static::paxMismatch($get('addons') ?? [], (int) $get('pax_count')))
                    ->visible(fn (Get $get): bool => static::paxMismatch($get('addons') ?? [], (int) $get('pax_count')) !== null)
                    ->color('warning'),
                TextEntry::make('addons_total')
                    ->label('Add-ons total')
                    ->helperText('Approved and booked add-ons.')
                    ->state(fn (Get $get): string => Money::format(static::addonsTotal($get('addons') ?? []), BookingFormState::currency()))
                    ->weight('bold'),
            ])
            ->collapsible()
            ->columnSpanFull();
    }

    /**
     * Quantities are never changed automatically, so point out per-person add-ons whose quantity
     * differs from the number travelling.
     *
     * @param  array<array-key, array<string, mixed>>  $addons
     */
    private static function paxMismatch(array $addons, int $pax): ?string
    {
        $live = collect($addons)->whereIn('status', ['approved', 'booked']);
        $perPerson = Service::query()
            ->whereKey($live->pluck('service_id')->filter()->all())
            ->where('pricing_unit', PricingUnit::PerPerson->value)
            ->pluck('id')
            ->all();
        $names = $live
            ->filter(fn (array $addon): bool => in_array((int) ($addon['service_id'] ?? 0), $perPerson, true) && (int) ($addon['quantity'] ?? 1) !== $pax)
            ->map(fn (array $addon): string => ($addon['name'] ?? 'Add-on').' × '.(int) ($addon['quantity'] ?? 1));

        return $names->isEmpty() ? null : "Priced per person but not for all {$pax} travellers: ".$names->implode(', ').'.';
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $addons
     */
    private static function addonsTotal(array $addons): int
    {
        return (int) collect($addons)
            ->whereIn('status', ['approved', 'booked'])
            ->sum(fn (array $addon): int => Money::toCents($addon['price'] ?? 0) ?? 0);
    }
}
