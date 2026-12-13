<?php

namespace App\Filament\Tenant\Resources;

use App\Enums\LeadOrigin;
use App\Enums\LeadStatus;
use App\Filament\Forms\Components\CountrySelect;
use App\Filament\Forms\Components\PhoneInput;
use App\Filament\Tenant\Resources\LeadResource\Pages;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\LeadCustomField;
use App\Models\TenantUser;
use App\Support\StatusColor;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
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
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class LeadResource extends Resource
{
    protected static ?string $model = Lead::class;

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-funnel';

    protected static UnitEnum|string|null $navigationGroup = 'CRM';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('customer_id')
                ->label('Existing customer')
                ->relationship('customer', 'full_name')
                ->searchable()
                ->preload()
                ->live()
                ->info('Leave empty for a new enquiry. A matching email is linked automatically, and an account is only created on conversion.')
                ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                    $customer = blank($state) ? null : Customer::query()->find($state);

                    if ($customer === null) {
                        return;
                    }

                    foreach (['full_name' => 'full_name', 'email' => 'email', 'country_id' => 'country_of_residence_id', 'mobile_dial_code' => 'mobile_dial_code', 'mobile_number' => 'mobile_number'] as $field => $attribute) {
                        if (blank($get($field))) {
                            $set($field, $customer->getAttribute($attribute));
                        }
                    }
                }),
            TextInput::make('full_name')->label('Full name')->required()->maxLength(255),
            TextInput::make('email')
                ->email()
                ->maxLength(255)
                ->required(fn (Get $get): bool => blank($get('mobile_number')))
                ->live(onBlur: true)
                ->validationMessages(['required' => 'Enter an email address or a mobile number.']),
            PhoneInput::preselectedBy(
                CountrySelect::make('country_id')->label('Country'),
                fn (): array => ['mobile'],
            ),
            PhoneInput::make('mobile', 'Mobile number'),
            Select::make('origin')->options(LeadOrigin::class)->required()->default(LeadOrigin::Manual->value)->live(),
            TextInput::make('source')->maxLength(255)
                ->required(fn (Get $get): bool => static::isOtherOrigin($get('origin')))
                ->info(fn (Get $get): ?string => static::isOtherOrigin($get('origin')) ? 'Say where this lead came from.' : null),
            TextInput::make('destination')->maxLength(255),
            TextInput::make('trip_type')->maxLength(255),
            TextInput::make('pax_count')->numeric()->integer()->minValue(1)->required()->default(1),
            TextInput::make('budget_range')->maxLength(255),
            Select::make('status')->options(LeadStatus::class)->required()->default(LeadStatus::New->value),
            Select::make('assigned_staff_id')
                ->label('Assigned staff')
                ->options(fn (): array => TenantUser::query()->orderBy('name')->pluck('name', 'id')->all())
                ->searchable(),
            DatePicker::make('follow_up_date'),
            Section::make('Questions and answers')
                ->description('Extra details from the inquiry form or added by staff.')
                ->schema([
                    Repeater::make('customFields')
                        ->relationship()
                        ->hiddenLabel()
                        ->orderColumn('sort_order')
                        ->schema([
                            TextInput::make('question')
                                ->maxLength(LeadCustomField::QUESTION_MAX_LENGTH)
                                ->requiredWithout('answer')
                                ->validationMessages(['required_without' => 'Enter a question or an answer.']),
                            Textarea::make('answer')->rows(2)->maxLength(LeadCustomField::ANSWER_MAX_LENGTH),
                        ])
                        ->columns(2)
                        ->defaultItems(0)
                        ->maxItems(LeadCustomField::MAX_PER_LEAD)
                        ->addActionLabel('Add question'),
                ])
                ->columnSpanFull(),
            Textarea::make('notes')->limit(2000)->rows(4)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('opened_at')
                ->label('')
                ->badge()
                ->color(StatusColor::for('new'))
                ->state(fn (Lead $record): ?string => $record->opened_at === null ? 'New' : null),
            TextColumn::make('full_name')
                ->label('Name')
                ->state(fn (Lead $record): string => $record->contactName())
                ->description(fn (Lead $record): ?string => $record->email)
                ->searchable(['full_name', 'email']),
            TextColumn::make('customer_id')
                ->label('Customer')
                ->badge()
                ->color('success')
                ->state(fn (Lead $record): ?string => $record->customer_id === null ? null : 'Customer'),
            TextColumn::make('destination')->searchable(),
            TextColumn::make('origin')->badge()->color('gray')
                ->formatStateUsing(fn (string $state): string => LeadOrigin::tryFrom($state)?->getLabel() ?? $state),
            TextColumn::make('status')->badge()->sortable()
                ->formatStateUsing(fn (string $state): string => LeadStatus::tryFrom($state)?->getLabel() ?? $state)
                ->color(fn (string $state): string => StatusColor::for($state)),
            TextColumn::make('assignedStaff.name')->label('Assigned to'),
            TextColumn::make('follow_up_date')->date()->sortable(),
        ])->filters([
            SelectFilter::make('status')->options(LeadStatus::class),
        ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    DeleteAction::make(),
                ]),
            ])
            ->defaultSort(fn (Builder $query): Builder => static::applyDefaultSort($query));
    }

    /**
     * Leads nobody has opened come first (newest first), then open leads by the nearest follow-up
     * date (overdue first, undated last), then won and lost ones.
     *
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    private static function applyDefaultSort(Builder $query): Builder
    {
        $closed = LeadStatus::closedValues();

        return $query
            ->orderByRaw('case when opened_at is null then 0 else 1 end')
            ->orderByRaw('case when opened_at is null then created_at end desc')
            ->orderByRaw('case when status in (?, ?) then 1 else 0 end', $closed)
            ->orderByRaw('case when follow_up_date is null then 1 else 0 end')
            ->orderBy('follow_up_date')
            ->orderByDesc('created_at');
    }

    private static function isOtherOrigin(mixed $origin): bool
    {
        return ($origin instanceof LeadOrigin ? $origin->value : $origin) === LeadOrigin::Other->value;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLeads::route('/'),
            'create' => Pages\CreateLead::route('/create'),
            'edit' => Pages\EditLead::route('/{record}/edit'),
        ];
    }
}
