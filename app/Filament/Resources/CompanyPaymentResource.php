<?php

namespace App\Filament\Resources;

use App\Filament\Forms\Components\MoneyInput;
use App\Filament\Resources\CompanyPaymentResource\Pages;
use App\Models\Company;
use App\Models\CompanyInvoice;
use App\Models\CompanyPayment;
use App\Support\Currencies;
use App\Support\Money;
use App\Support\StatusColor;
use BackedEnum;
use Closure;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use UnitEnum;

class CompanyPaymentResource extends Resource
{
    protected static ?string $model = CompanyPayment::class;

    protected static ?string $modelLabel = 'transaction';

    protected static ?string $navigationLabel = 'Transactions';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-banknotes';

    protected static UnitEnum|string|null $navigationGroup = 'Billing';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Transaction')
                    ->columnSpanFull()
                    ->schema([
                        Select::make('company_id')->label('Company')
                            ->options(fn (?CompanyPayment $record): array => CompanyInvoiceResource::companyOptions($record?->company_id))
                            ->searchable()
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                $set('company_invoice_id', null);
                                $set('currency', Company::query()->find($get('company_id'))?->currency ?? Currencies::defaultCode());
                            }),
                        Select::make('company_invoice_id')->label('Invoice (optional)')
                            ->placeholder('Advance — not for an invoice yet')
                            ->info('Leave empty for an advance payment. You can link it to an invoice later.')
                            ->options(fn (Get $get, ?CompanyPayment $record): array => static::invoiceOptions($get('company_id'), $record))
                            ->searchable()
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set, string $operation): void {
                                $invoice = CompanyInvoice::query()->find($get('company_invoice_id'));

                                if ($invoice === null) {
                                    return;
                                }

                                $set('currency', $invoice->currency);

                                // Linking an advance later must not change the amount that was received.
                                if ($operation === 'create') {
                                    $set('amount', Money::toDecimal(max(0, $invoice->balanceDue())));
                                }
                            }),
                        ...static::detailFields(
                            fn (Get $get): ?int => (int) $get('company_id') ?: null,
                            fn (Get $get): ?CompanyInvoice => CompanyInvoice::query()->find($get('company_invoice_id')),
                        ),
                    ])
                    ->columns(2),
            ]);
    }

    /**
     * The fields of a transaction, shared by this page and the invoice's own Payments tab.
     *
     * @param  Closure(Get): ?int  $companyId
     * @param  Closure(Get): ?CompanyInvoice  $invoice
     * @return array<Component>
     */
    public static function detailFields(Closure $companyId, Closure $invoice): array
    {
        return [
            MoneyInput::make('amount')->label('Amount')->minValue(0.01)->required()
                ->default(fn (Get $get): ?int => ($for = $invoice($get)) === null ? null : max(0, $for->balanceDue())),
            Select::make('currency')
                ->options(fn (?CompanyPayment $record): array => Currencies::options($record?->currency))
                ->required()
                ->default(fn (Get $get): string => $invoice($get)?->currency ?? Currencies::defaultCode())
                ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $invoice): void {
                    $currency = $invoice($get)?->currency;

                    if ($currency !== null && $currency !== $value) {
                        $fail("This invoice is in {$currency}. The payment must be recorded in {$currency} too.");
                    }
                }),
            Select::make('method')->options([
                'bank_transfer' => 'Bank transfer',
                'card' => 'Card',
                'cash' => 'Cash',
                'paypal' => 'PayPal',
                'other' => 'Other',
            ])->required(),
            Select::make('type')->options([
                'advance' => 'Advance',
                'installment' => 'Installment',
                'final' => 'Final',
                'refund' => 'Refund',
            ])->required()->default('installment'),
            Select::make('status')->options([
                'pending' => 'Pending',
                'completed' => 'Completed',
                'failed' => 'Failed',
                'refunded' => 'Refunded',
            ])->required()->default('completed'),
            TextInput::make('transaction_ref')->label('Transaction reference')->maxLength(255)
                ->rule(fn (Get $get, ?CompanyPayment $record) => Rule::unique('company_payments', 'transaction_ref')
                    ->where('company_id', $companyId($get))
                    ->ignore($record?->getKey()))
                ->validationMessages(['unique' => 'This company already has a transaction with this reference.']),
            DateTimePicker::make('paid_at')->default(now()),
            Textarea::make('notes')->limit(500),
        ];
    }

    public static function invoiceColumn(): TextColumn
    {
        return TextColumn::make('invoice.invoice_no')->label('Invoice')->searchable()->sortable()->placeholder('Advance');
    }

    /**
     * @return array<TextColumn>
     */
    public static function detailColumns(): array
    {
        return [
            TextColumn::make('amount')->currencyAmount(fn (CompanyPayment $record): string => $record->currency)->sortable(),
            TextColumn::make('type')->badge(),
            TextColumn::make('method')->badge()->color('gray'),
            TextColumn::make('status')->badge()
                ->color(fn (string $state): string => StatusColor::for($state)),
            TextColumn::make('transaction_ref')->label('Reference')->searchable()->placeholder('—'),
            TextColumn::make('paid_at')->dateTime('M j, Y H:i')->sortable(),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['company', 'invoice']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('company.name')->label('Company')->searchable()->sortable(),
                static::invoiceColumn(),
                ...static::detailColumns(),
            ])
            ->defaultSort('created_at', 'desc')
            ->striped();
    }

    /**
     * The company's issued invoices. Paid ones are included because a refund is recorded on them.
     *
     * @return array<int, string>
     */
    private static function invoiceOptions(mixed $companyId, ?CompanyPayment $record): array
    {
        if (blank($companyId)) {
            return [];
        }

        return CompanyInvoice::query()
            ->where('company_id', $companyId)
            ->where(fn (Builder $query): Builder => $query
                ->whereNotIn('status', ['draft', 'cancelled'])
                ->orWhere('id', $record?->company_invoice_id))
            ->latest('id')
            ->get()
            ->mapWithKeys(fn (CompanyInvoice $invoice): array => [
                $invoice->id => $invoice->invoice_no.' — '.Money::format($invoice->balanceDue(), $invoice->currency).' due',
            ])
            ->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCompanyPayments::route('/'),
            'create' => Pages\CreateCompanyPayment::route('/create'),
            'edit' => Pages\EditCompanyPayment::route('/{record}/edit'),
        ];
    }
}
