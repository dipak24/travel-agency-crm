<?php

namespace App\Filament\Tenant\Resources\PaymentMethodResource\Pages;

use App\Filament\Tenant\Actions\PaymentDetailsActions;
use App\Filament\Tenant\Resources\PaymentMethodResource;
use App\Models\Customer;
use App\Services\ManualPaymentLinks;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;

class ListPaymentMethods extends ListRecords
{
    protected static string $resource = PaymentMethodResource::class;

    protected function getHeaderActions(): array
    {
        $available = fn (): bool => app(ManualPaymentLinks::class)->isAvailable(auth('tenant')->user()->tenant_id);

        return [
            PaymentDetailsActions::copyLink(fn () => null)->visible($available)->color('gray'),
            Action::make('emailPaymentDetails')
                ->label('Email to customer')
                ->icon('heroicon-o-envelope')
                ->color('gray')
                ->visible($available)
                ->schema([
                    Select::make('customer_id')
                        ->label('Customer')
                        ->required()
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => Customer::query()
                            ->whereNotNull('email')
                            ->where(fn ($query) => $query->whereLike('full_name', "%{$search}%")->orWhereLike('email', "%{$search}%"))
                            ->limit(30)
                            ->pluck('full_name', 'id')
                            ->all())
                        ->getOptionLabelUsing(fn (mixed $value): ?string => Customer::query()->find($value)?->full_name),
                ])
                ->action(fn (array $data) => PaymentDetailsActions::send(Customer::query()->findOrFail($data['customer_id']))),
            CreateAction::make(),
        ];
    }
}
