<?php

namespace App\Filament\Tenant\Resources\BookingResource\Schemas;

use App\Filament\Forms\Components\MoneyInput;
use App\Filament\Tenant\Resources\BookingResource;
use App\Filament\Tenant\Resources\BookingResource\BookingFormState;
use App\Filament\Tenant\Resources\InvoiceResource;
use App\Models\Booking;
use App\Models\FixedDeparture;
use App\Models\Invoice;
use App\Models\Package;
use App\Models\Payment;
use App\Services\BookingInvoicing;
use App\Services\BookingPricing;
use App\Support\Money;
use App\Support\StatusColor;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn as InfolistColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * The price breakdown, discounts, invoices and payments.
 */
class PaymentSummaryTab
{
    /**
     * @return array<int, Component>
     */
    public static function components(): array
    {
        return [
            static::priceSummarySection(),
            static::paymentsSection(),
        ];
    }

    private static function priceSummarySection(): Section
    {
        return Section::make('Price summary')
            ->description('Updates as you edit and is calculated again on the server when you save. A saved booking keeps the rates it was booked at.')
            ->key('price-summary')
            ->headerActions([
                static::recalculatePriceAction(),
                static::currentPackagePriceAction(),
            ])
            ->schema([
                TextEntry::make('price_breakdown')
                    ->hiddenLabel()
                    ->state(fn ($livewire, ?Booking $record): HtmlString => BookingResource::renderQuote($livewire->data ?? [], $record))
                    ->html()
                    ->columnSpanFull(),
                TextEntry::make('invoicing_gap')
                    ->label('Invoicing')
                    ->state(fn (?Booking $record): ?string => static::invoicingGap($record))
                    ->visible(fn (?Booking $record): bool => static::invoicingGap($record) !== null)
                    ->color('warning')
                    ->columnSpanFull(),
                Hidden::make('refresh_rates')->dehydrated(false),
                TextInput::make('promo_code')
                    ->label('Promo code')
                    ->maxLength(50)
                    ->live(onBlur: true)
                    ->columnSpanFull(),
                MoneyInput::make('staff_discount_amount')
                    ->label('Discount')
                    ->minValue(0)
                    ->default(0)
                    ->live(onBlur: true),
                TextInput::make('staff_discount_reason')
                    ->label('Reason for discount')
                    ->maxLength(255)
                    ->required(fn (Get $get): bool => (float) $get('staff_discount_amount') > 0),
                MoneyInput::make('surcharge_amount')
                    ->label('Surcharge')
                    ->minValue(0)
                    ->default(0)
                    ->live(onBlur: true),
                TextInput::make('surcharge_reason')
                    ->label('Reason for surcharge')
                    ->maxLength(255)
                    ->required(fn (Get $get): bool => (float) $get('surcharge_amount') > 0),
            ])
            ->columns(2)
            ->columnSpanFull();
    }

    /**
     * What has been invoiced and paid against the saved booking.
     */
    private static function paymentsSection(): Section
    {
        $money = fn (int $amount): string => Money::format($amount, BookingFormState::currency());
        // Hidden on the create page, but Filament still evaluates these there, without a record.
        $summary = fn (?Booking $record): array => $record === null
            ? ['due' => 0, 'paid' => 0, 'voucher' => 0, 'balance' => 0, 'status' => 'Unpaid']
            : app(BookingInvoicing::class)->paymentSummary($record);

        return Section::make('Payments')
            ->description('As saved. Payments are recorded on the invoice.')
            ->visibleOn('edit')
            ->schema([
                TextEntry::make('payment_total')->label('Total due')->state(fn (?Booking $record): string => $money($summary($record)['due'])),
                TextEntry::make('payment_paid')->label('Amount paid')
                    ->state(fn (?Booking $record): string => $money($summary($record)['paid']))
                    ->helperText(fn (?Booking $record): ?string => $summary($record)['voucher'] > 0 ? 'Includes '.$money($summary($record)['voucher']).' of gift voucher credit.' : null),
                TextEntry::make('payment_balance')->label('Remaining balance')->state(fn (?Booking $record): string => $money($summary($record)['balance']))->weight('bold'),
                TextEntry::make('payment_status')->label('Payment status')->badge()
                    ->state(fn (?Booking $record): string => $summary($record)['status'])
                    ->color(fn (string $state): string => BookingInvoicing::paymentStatusColor($state)),
                RepeatableEntry::make('invoices')
                    ->placeholder('No invoice yet.')
                    ->table([
                        InfolistColumn::make('Invoice'),
                        InfolistColumn::make('Status'),
                        InfolistColumn::make('Total'),
                        InfolistColumn::make('Balance'),
                    ])
                    ->schema([
                        TextEntry::make('invoice_no')
                            ->url(fn (Invoice $record): ?string => InvoiceResource::canView($record) ? InvoiceResource::getUrl('view', ['record' => $record]) : null)
                            ->color('primary'),
                        TextEntry::make('status')->badge()->color(fn (?string $state): string => StatusColor::for($state))
                            ->formatStateUsing(fn (string $state): string => Str::headline($state)),
                        TextEntry::make('total')->state(fn (Invoice $record): string => Money::format($record->total, $record->currency)),
                        TextEntry::make('balance')->state(fn (Invoice $record): string => Money::format($record->balanceDue(), $record->currency)),
                    ])
                    ->columnSpanFull(),
                RepeatableEntry::make('payments')
                    ->placeholder('No payment yet.')
                    ->table([
                        InfolistColumn::make('Paid at'),
                        InfolistColumn::make('Method'),
                        InfolistColumn::make('Status'),
                        InfolistColumn::make('Amount'),
                        InfolistColumn::make('Reference'),
                    ])
                    ->schema([
                        TextEntry::make('paid_at')->dateTime('M j, Y H:i')->placeholder('—'),
                        TextEntry::make('method')->badge()->color('gray')
                            ->formatStateUsing(fn (string $state): string => Str::headline($state)),
                        TextEntry::make('status')->badge()
                            ->formatStateUsing(fn (string $state): string => Payment::statusOptions()[$state] ?? $state)
                            ->color(fn (string $state): string => Payment::statusColor($state)),
                        TextEntry::make('amount')->state(fn (Payment $record): string => ($record->type === 'refund' ? '− ' : '').Money::format($record->amount, $record->currency)),
                        TextEntry::make('transaction_ref')->placeholder('—'),
                    ])
                    ->columnSpanFull(),
            ])
            ->columns(4)
            ->columnSpanFull();
    }

    /**
     * Works the price out again from the form as it stands, unsaved changes included, at the
     * booking's own rates. Nothing is stored until the booking is saved.
     */
    private static function recalculatePriceAction(): Action
    {
        return Action::make('recalculatePrice')
            ->label('Recalculate price')
            ->icon('heroicon-o-calculator')
            ->color('gray')
            ->action(function (Get $get, Set $set, $livewire, ?Booking $record): void {
                $set('addons', array_map(fn (array $addon): array => [
                    ...$addon,
                    'price' => round((float) ($addon['unit_price'] ?? 0) * max(1, (int) ($addon['quantity'] ?? 1)), 2),
                ], $get('addons') ?? []));
                BookingInformationTab::fillEndDate($get, $set);

                $total = BookingFormState::quote($livewire->data ?? [], $record)->total;

                Notification::make()
                    ->title('Price recalculated: '.Money::format($total, BookingFormState::currency()))
                    ->body('Save the booking to keep it.')
                    ->success()
                    ->send();
            });
    }

    private static function currentPackagePriceAction(): Action
    {
        return Action::make('useCurrentPackagePrice')
            ->label('Update to current package price')
            ->icon('heroicon-o-arrow-path')
            ->color('warning')
            ->visible(fn (Get $get, ?Booking $record): bool => $record !== null && filled($get('package_id')))
            ->requiresConfirmation()
            ->modalDescription('Replaces the price per person and group discount this booking was made at with today\'s. Nothing changes until you save.')
            ->action(function (Get $get, Set $set): void {
                $package = Package::query()->find($get('package_id'));

                if ($package === null) {
                    return;
                }

                $departure = FixedDeparture::query()->find($get('fixed_departure_id'));
                $set('per_person_price', Money::toDecimal(app(BookingPricing::class)->defaultPerPersonPrice($package, $departure)));
                $set('refresh_rates', true);
            });
    }

    /**
     * How the saved booking total differs from what its invoices cover, once it has any.
     */
    private static function invoicingGap(?Booking $record): ?string
    {
        if ($record === null || ! $record->invoices()->where('status', '!=', 'cancelled')->exists()) {
            return null;
        }

        $gap = app(BookingInvoicing::class)->uninvoiced($record);

        return match (true) {
            $gap > 0 => 'Not yet invoiced: '.Money::format($gap, BookingFormState::currency()),
            $gap < 0 => 'Invoiced '.Money::format(-$gap, BookingFormState::currency()).' more than the booking now costs.',
            default => null,
        };
    }
}
