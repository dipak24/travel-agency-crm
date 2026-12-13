<?php

namespace App\Filament\Tenant\Actions;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Notifications\ManualPaymentDetails;
use App\Services\InvoicePaymentLinks;
use App\Services\Mail\TenantMailer;
use App\Services\ManualPaymentLinks;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;

/**
 * "Copy link" and "Email to customer" for the manual payment details page, shared by the invoice,
 * booking and payment method screens.
 */
class PaymentDetailsActions
{
    /**
     * @param  Closure(mixed): ?Invoice  $invoice  receives the action's record, if it has one
     */
    public static function copyLink(Closure $invoice, string $name = 'copyPaymentDetailsLink'): Action
    {
        $links = fn (): ManualPaymentLinks => app(ManualPaymentLinks::class);
        $days = fn (Get $get): int => (int) ($get('link_valid_days') ?: InvoicePaymentLinks::DEFAULT_DAYS);

        return Action::make($name)
            ->label('Copy bank details link')
            ->icon('heroicon-o-building-library')
            ->modalHeading('Bank and manual payment details')
            ->modalDescription('A page with your manual payment methods. Send the link by WhatsApp, SMS or email; no login is needed.')
            ->schema(fn (?Invoice $record = null): array => [
                Select::make('link_valid_days')
                    ->label('Link valid for')
                    ->options(InvoicePaymentLinks::EXPIRY_OPTIONS)
                    ->default(InvoicePaymentLinks::DEFAULT_DAYS)
                    ->selectablePlaceholder(false)
                    ->live(),
                TextEntry::make('payment_details_link')
                    ->label('Link')
                    ->state(fn (Get $get): string => $links()->url(self::tenant(), $invoice($record), $days($get)))
                    ->copyable()
                    ->copyMessage('Link copied')
                    ->fontFamily('mono'),
                TextEntry::make('payment_details_message')
                    ->label('Message to send')
                    ->state(fn (Get $get): string => $links()->shareMessage(self::tenant(), $invoice($record), $links()->url(self::tenant(), $invoice($record), $days($get)), $days($get)))
                    ->copyable()
                    ->copyMessage('Message copied'),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /**
     * @param  Closure(mixed): ?Invoice  $invoice  receives the action's record, if it has one
     * @param  Closure(mixed): ?Customer  $customer
     */
    public static function email(Closure $invoice, Closure $customer, string $name = 'emailPaymentDetails'): Action
    {
        return Action::make($name)
            ->label('Email bank details')
            ->icon('heroicon-o-envelope')
            ->requiresConfirmation()
            ->modalDescription(fn (?Invoice $record = null): string => "Email your manual payment details to {$customer($record)?->email}?")
            ->action(fn (?Invoice $record = null) => self::send($customer($record), $invoice($record)));
    }

    public static function send(Customer $customer, ?Invoice $invoice = null): void
    {
        $tenant = self::tenant();
        $url = app(ManualPaymentLinks::class)->url($tenant, $invoice);

        if (! app(TenantMailer::class)->send($tenant->id, $customer, new ManualPaymentDetails($tenant->id, $url, $invoice))) {
            Notification::make()->title('Payment details failed to send')->body('Check the tenant\'s mail settings.')->danger()->send();

            return;
        }

        Notification::make()->title('Payment details sent')->success()->send();
    }

    private static function tenant(): Tenant
    {
        return auth('tenant')->user()->tenant;
    }
}
