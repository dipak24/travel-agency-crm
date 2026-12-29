<?php

namespace App\Filament\Resources;

use App\Filament\Forms\Components\MoneyInput;
use App\Filament\Forms\Components\PhoneInput;
use App\Filament\Resources\CompanyInvoiceResource\Pages;
use App\Filament\Resources\CompanyInvoiceResource\RelationManagers\PaymentsRelationManager;
use App\Models\Company;
use App\Models\CompanyInvoice;
use App\Models\CompanySubscription;
use App\Support\Currencies;
use App\Support\Money;
use App\Support\StatusColor;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use UnitEnum;

class CompanyInvoiceResource extends Resource
{
    protected static ?string $model = CompanyInvoice::class;

    protected static ?string $modelLabel = 'invoice';

    protected static ?string $navigationLabel = 'Invoices';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-document-currency-dollar';

    protected static UnitEnum|string|null $navigationGroup = 'Billing';

    protected static ?int $navigationSort = -1;

    /**
     * @return array<string, string>
     */
    public static function itemTypeOptions(): array
    {
        return [
            'subscription' => 'Subscription',
            'hosting' => 'Hosting',
            'domain' => 'Domain',
            'service_fee' => 'Service fee',
            'setup_fee' => 'Setup fee',
            'other' => 'Other',
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Invoice')
                    ->columnSpanFull()
                    ->schema([
                        Select::make('company_id')->label('Company')
                            ->options(fn (?CompanyInvoice $record): array => static::companyOptions($record?->company_id))
                            ->searchable()
                            ->required()
                            ->disabled(static::isLocked(...))
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                $company = Company::query()->find($get('company_id'));

                                $set('company_subscription_id', null);

                                foreach ($company?->billedDetails() ?? [] as $field => $value) {
                                    $set($field, $value);
                                }

                                if ($company !== null) {
                                    $set('currency', $company->currency);
                                }
                            }),
                        // After that the status follows from the actions and the recorded payments.
                        Select::make('status')->options([
                            'draft' => 'Draft',
                            'issued' => 'Issued',
                        ])->required()->default('draft')->visibleOn('create'),
                        Placeholder::make('status_display')->label('Status')->visibleOn('edit')
                            ->content(fn (CompanyInvoice $record): string => Str::headline($record->status)),
                        Select::make('company_subscription_id')
                            ->label('Plan (optional)')
                            ->info('Links this invoice to the company plan it covers.')
                            ->options(fn (Get $get): array => blank($get('company_id')) ? [] : CompanySubscription::query()
                                ->where('company_id', $get('company_id'))
                                ->with('plan')
                                ->get()
                                ->mapWithKeys(fn (CompanySubscription $subscription): array => [
                                    $subscription->id => sprintf('%s (%s)', $subscription->plan->label(), $subscription->status),
                                ])->all())
                            ->searchable(),
                        TextInput::make('invoice_no')
                            ->label('Invoice number')
                            ->readOnly()
                            ->info('Auto-generated when the invoice is created.')
                            ->hiddenOn('create'),
                        Select::make('currency')->options(fn (?CompanyInvoice $record): array => Currencies::options($record?->currency))->required()->default(fn (): string => Currencies::defaultCode()),
                        DatePicker::make('issue_date')->native(false)->required()->default(now()->toDateString()),
                        DatePicker::make('due_date')->native(false)->afterOrEqual('issue_date'),
                        MoneyInput::make('tax')->label('Tax')->minValue(0)->default(0),
                        MoneyInput::make('discount')->label('Discount')->minValue(0)->default(0),
                        Textarea::make('notes')->limit(500),
                    ])
                    ->columns(2),
                Section::make('Billed to')
                    ->columnSpanFull()
                    ->description('Filled in from the company and kept on this invoice, so later changes to the company don\'t affect it. Locked once the invoice is issued.')
                    ->disabled(static::isLocked(...))
                    ->schema([
                        TextInput::make('billed_name')->label('Name')->required()->maxLength(255),
                        TextInput::make('billed_pan_number')->label('PAN number')->maxLength(30),
                        TextInput::make('billed_email')->label('Email')->email()->maxLength(255),
                        PhoneInput::make('billed_phone', 'Phone number'),
                        TextInput::make('billed_address')->label('Address')->maxLength(255)->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('Totals')
                    ->columnSpanFull()
                    ->visibleOn('edit')
                    ->schema([
                        Placeholder::make('subtotal_display')->label('Subtotal')->content(fn (CompanyInvoice $record): string => Money::format($record->subtotal, $record->currency)),
                        Placeholder::make('total_display')->label('Total')->content(fn (CompanyInvoice $record): string => Money::format($record->total, $record->currency)),
                        Placeholder::make('paid_display')->label('Amount paid')->content(fn (CompanyInvoice $record): string => Money::format($record->paidAmount(), $record->currency)),
                        Placeholder::make('balance_display')->label('Balance due')->content(fn (CompanyInvoice $record): string => Money::format($record->balanceDue(), $record->currency)),
                    ])
                    ->columns(2),
                Section::make('Line items')
                    ->columnSpanFull()
                    ->description('Subtotal and total are recalculated automatically from these lines when you save.')
                    ->schema([
                        Repeater::make('items')
                            ->hiddenLabel()
                            ->schema([
                                Select::make('type')->options(self::itemTypeOptions())->required()->default('other'),
                                TextInput::make('description')->required()->columnSpan(2),
                                TextInput::make('qty')->numeric()->integer()->minValue(1)->default(1)->required(),
                                MoneyInput::make('unit_price')->label('Unit price')->minValue(0)->default(0)->required(),
                                DatePicker::make('period_start')->label('Period from')->native(false),
                                DatePicker::make('period_end')->label('Period to')->native(false)->afterOrEqual('period_start'),
                            ])
                            ->columns(5)
                            ->defaultItems(0)
                            ->addActionLabel('Add line item')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Issued invoices keep the customer they were issued to.
     */
    private static function isLocked(?CompanyInvoice $record): bool
    {
        return $record !== null && $record->status !== 'draft';
    }

    /**
     * Companies to pick from; a record's own company stays listed after it is deleted.
     *
     * @return array<int, string>
     */
    public static function companyOptions(?int $keep = null): array
    {
        return Company::query()
            ->withTrashed()
            ->where(fn (Builder $query): Builder => $query->whereNull('deleted_at')->orWhere('id', $keep))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * The company whose page linked here (?company_id=…), to start the form from.
     */
    public static function requestedCompany(): ?Company
    {
        $id = request()->query('company_id');

        return is_numeric($id) ? Company::query()->find((int) $id) : null;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['company', 'items']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('invoice_no')->label('Invoice')->searchable()->sortable(),
                TextColumn::make('billed_name')->label('Company')->searchable()->sortable(),
                TextColumn::make('status')->badge()->sortable()
                    ->color(fn (string $state): string => StatusColor::for($state)),
                TextColumn::make('total')->currencyAmount(fn (CompanyInvoice $record): string => $record->currency)->sortable(),
                TextColumn::make('balance_due')->label('Balance due')->state(fn (CompanyInvoice $record): int => $record->balanceDue())->currencyAmount(fn (CompanyInvoice $record): string => $record->currency),
                TextColumn::make('due_date')->date('M j, Y')->sortable()->placeholder('—'),
            ])
            ->defaultSort('created_at', 'desc')
            ->striped()
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    static::issueAction(),
                    static::cancelAction(),
                    static::pdfAction(),
                ])
                    ->label('Actions')
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->color('gray')
                    ->size('sm')
                    ->tooltip('Actions'),
            ]);
    }

    public static function issueAction(): Action
    {
        return Action::make('issue')
            ->label('Mark issued')
            ->icon('heroicon-o-paper-airplane')
            ->color('info')
            ->requiresConfirmation()
            ->modalDescription('The customer details can\'t be changed afterwards. A draft from an earlier day is dated today, with the same number of days to pay.')
            ->visible(fn (CompanyInvoice $record): bool => $record->status === 'draft')
            ->action(fn (CompanyInvoice $record) => $record->issue());
    }

    public static function cancelAction(): Action
    {
        return Action::make('cancel')
            ->label('Cancel invoice')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->requiresConfirmation()
            ->visible(fn (CompanyInvoice $record): bool => ! in_array($record->status, ['paid', 'cancelled'], true))
            ->action(fn (CompanyInvoice $record) => $record->update(['status' => 'cancelled']));
    }

    public static function pdfAction(): Action
    {
        return Action::make('downloadPdf')
            ->label('Download PDF')
            ->icon('heroicon-o-arrow-down-tray')
            ->visible(fn (CompanyInvoice $record): bool => $record->status !== 'draft')
            ->url(fn (CompanyInvoice $record): string => route('filament.admin.company-invoices.pdf', ['invoice' => $record]), shouldOpenInNewTab: true);
    }

    public static function getRelations(): array
    {
        return [
            PaymentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCompanyInvoices::route('/'),
            'create' => Pages\CreateCompanyInvoice::route('/create'),
            'edit' => Pages\EditCompanyInvoice::route('/{record}/edit'),
        ];
    }
}
