<?php

namespace App\Filament\Resources;

use App\Filament\Forms\Components\PhoneInput;
use App\Filament\Resources\CompanyResource\Pages;
use App\Filament\Resources\CompanyResource\RelationManagers;
use App\Models\Company;
use App\Support\Currencies;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use UnitEnum;

class CompanyResource extends Resource
{
    protected static ?string $model = Company::class;

    protected static ?string $navigationLabel = 'Companies';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-briefcase';

    protected static UnitEnum|string|null $navigationGroup = 'Billing';

    protected static ?int $navigationSort = -3;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Account summary')
                    ->columnSpanFull()
                    ->visibleOn('edit')
                    ->schema([
                        Placeholder::make('outstanding')->label('Total due')
                            ->content(fn (Company $record): string => static::amounts($record->outstandingByCurrency())),
                        Placeholder::make('unallocated')->label('Payments not linked to an invoice')
                            ->content(fn (Company $record): string => static::amounts($record->unallocatedByCurrency())),
                        Placeholder::make('tenant_name')->label('Tenant (CRM login and site)')
                            ->content(fn (Company $record): string => $record->tenant?->name ?? 'None — billing only'),
                    ])
                    ->columns(3),
                Section::make('Company details')
                    ->columnSpanFull()
                    ->description('Used on new invoices. Invoices already created keep the details they were created with.')
                    ->schema([
                        TextInput::make('name')->label('Company name')->required()->maxLength(255),
                        TextInput::make('pan_number')->label('PAN number')->maxLength(30)
                            ->rules(fn (?Company $record): array => [
                                Rule::unique('companies', 'pan_number')->ignore($record?->getKey()),
                            ]),
                        TextInput::make('email')->label('Invoice email')->email()->maxLength(255)
                            ->rules(fn (?Company $record): array => [
                                Rule::unique('companies', 'email')->ignore($record?->getKey()),
                            ])
                            ->validationMessages(['unique' => 'Another company already uses this email.'])
                            ->helperText('The customer\'s accounts address, printed on the invoices you issue to them. It is not a login.'),
                        PhoneInput::make('phone', 'Phone number'),
                        TextInput::make('address')->maxLength(255)->columnSpanFull(),
                        Select::make('currency')->label('Default invoice currency')->searchable()
                            ->options(fn (?Company $record): array => Currencies::options($record?->currency))
                            ->required()
                            ->default(fn (): string => Currencies::defaultCode()),
                        // No SVG: one served from the public disk can carry script.
                        FileUpload::make('logo')
                            ->image()
                            ->disk('public')
                            ->directory('company-logos')
                            ->visibility('public')
                            ->imagePreviewHeight('120')
                            ->maxSize(2048)
                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                            ->info('PNG, JPEG or WebP, up to 2 MB. Copied to the tenant if you create one.'),
                        Textarea::make('notes')->label('Internal notes')->limit(1000)->columnSpanFull(),
                    ])
                    ->columns(2),
            ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('tenant');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('logo')->label('')
                    ->disk('public')
                    ->imageHeight(32)
                    ->extraImgAttributes(['style' => 'width:auto'])
                    ->defaultImageUrl(fn (Company $record): string => 'https://ui-avatars.com/api/?name='.urlencode($record->name).'&background=random'),
                TextColumn::make('name')->label('Company')->weight('bold')->searchable()->sortable()
                    ->description(fn (Company $record): ?string => $record->email),
                TextColumn::make('pan_number')->label('PAN')->searchable()->placeholder('—'),
                TextColumn::make('phone_number')->label('Phone')->searchable()->placeholder('—')
                    ->formatStateUsing(fn (Company $record): ?string => $record->formattedPhone('phone')),
                TextColumn::make('tenant.name')->label('Tenant')->placeholder('Billing only'),
                TextColumn::make('created_at')->label('Created')->date('M j, Y')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('name')
            ->striped()
            ->filters([
                TernaryFilter::make('tenant')->label('Uses the CRM')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->has('tenant'),
                        false: fn (Builder $query): Builder => $query->doesntHave('tenant'),
                    ),
                TrashedFilter::make(),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    // Its tenant would be left running with nobody to bill.
                    DeleteAction::make()->hidden(fn (Company $record): bool => $record->trashed() || $record->tenant !== null),
                    RestoreAction::make(),
                ])
                    ->label('Actions')
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->color('gray')
                    ->size('sm')
                    ->tooltip('Actions'),
            ]);
    }

    /**
     * @param  array<string, int>  $byCurrency
     */
    private static function amounts(array $byCurrency): string
    {
        return $byCurrency === []
            ? '—'
            : collect($byCurrency)->map(fn (int $cents, string $currency): string => Money::format($cents, $currency))->implode(', ');
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\SubscriptionsRelationManager::class,
            RelationManagers\InvoicesRelationManager::class,
            RelationManagers\PaymentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCompanies::route('/'),
            'create' => Pages\CreateCompany::route('/create'),
            'edit' => Pages\EditCompany::route('/{record}/edit'),
        ];
    }
}
