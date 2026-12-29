<?php

namespace App\Filament\Tenant\Resources;

use App\Enums\LeadStatus;
use App\Filament\Concerns\ConfiguresEmailCampaigns;
use App\Filament\Concerns\RequiresPlanFeature;
use App\Filament\Forms\Components\CountrySelect;
use App\Filament\Tenant\Resources\EmailCampaignResource\Pages;
use App\Models\EmailCampaign;
use App\Models\EmailTemplate;
use App\Services\Mail\CampaignSender;
use App\Support\PlanFeatures;
use BackedEnum;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use UnitEnum;

/**
 * Mass email to the agency's subscribers, customers, staff or leads, from one of its active marketing templates.
 */
class EmailCampaignResource extends Resource
{
    use ConfiguresEmailCampaigns, RequiresPlanFeature;

    protected static ?string $model = EmailCampaign::class;

    protected static ?string $navigationLabel = 'Campaigns';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-megaphone';

    protected static UnitEnum|string|null $navigationGroup = 'Communication';

    protected static ?int $navigationSort = 2;

    /**
     * EmailCampaign isn't BelongsToTenant (platform campaigns have no tenant), so scope explicitly.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->forTenant((int) auth('tenant')->user()?->tenant_id);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Campaign')
                ->schema([
                    TextInput::make('name')->required()->maxLength(255),
                    Select::make('template_id')
                        ->label('Campaign template')
                        ->options(fn (?EmailCampaign $record): array => EmailTemplate::query()
                            ->where('category', EmailTemplate::CATEGORY_MARKETING)
                            // Without Campaign Templates, a campaign keeps the one it already has.
                            ->when(! PlanFeatures::allowsCurrentTenant(PlanFeatures::CAMPAIGN_TEMPLATES), fn (Builder $query) => $query->whereKey($record?->template_id))
                            ->where('status', 'active')
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->info('Only active campaign templates are listed (Communication → Email Templates → Campaign templates).')
                        ->required(),
                    TextInput::make('subject_override')
                        ->label('Subject (optional)')
                        ->info('Leave empty to use the template\'s own subject.')
                        ->maxLength(255)
                        ->columnSpanFull(),
                    Select::make('audience_type')
                        ->label('Audience')
                        ->options(fn (): array => static::audienceOptions())
                        ->default(fn (): string => array_key_first(static::audienceOptions()))
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => $set('audience_filter.selected_ids', []))
                        ->required(),
                    Radio::make('audience_filter.selection')
                        ->label('Send to')
                        ->options(['all' => 'Everyone in this list', 'selected' => 'Selected people'])
                        ->default('all')
                        ->live()
                        ->required()
                        ->columnSpanFull(),
                    CheckboxList::make('audience_filter.customer_types')
                        ->label('Customer types')
                        ->info('Leave all unchecked to include every customer.')
                        ->options(['individual' => 'Individual', 'agency' => 'Agency', 'group_leader' => 'Group leader'])
                        ->visible(fn (Get $get): bool => $get('audience_type') === 'customers'),
                    CountrySelect::make('audience_filter.country_ids')
                        ->label('Countries')
                        ->multiple()
                        ->info('Leave empty to include every country.')
                        ->visible(fn (Get $get): bool => $get('audience_type') === 'subscribers'),
                    CheckboxList::make('audience_filter.lead_statuses')
                        ->label('Lead statuses')
                        ->info('Leads have not signed up for marketing email. Leave all unchecked to include every status.')
                        ->options(LeadStatus::class)
                        ->columns(3)
                        ->visible(fn (Get $get): bool => $get('audience_type') === 'leads'),
                    Select::make('audience_filter.selected_ids')
                        ->label('People')
                        ->multiple()
                        ->searchable()
                        ->required()
                        ->getSearchResultsUsing(fn (string $search, Get $get): array => static::peopleOptions(
                            (string) $get('audience_type'),
                            fn (Builder $query): Builder => static::applyPersonSearch($query, (string) $get('audience_type'), $search)->limit(50),
                        ))
                        ->getOptionLabelsUsing(fn (array $values, Get $get): array => static::peopleOptions(
                            (string) $get('audience_type'),
                            fn (Builder $query): Builder => $query->whereKey($values),
                        ))
                        ->visible(fn (Get $get): bool => $get('audience_filter.selection') === 'selected')
                        ->columnSpanFull(),
                ])
                ->columns(2)
                ->columnSpanFull(),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private static function audienceOptions(): array
    {
        $audiences = CampaignSender::AUDIENCES[EmailCampaign::OWNER_TENANT];

        return PlanFeatures::allowsCurrentTenant(PlanFeatures::SUBSCRIBERS) ? $audiences : Arr::except($audiences, 'subscribers');
    }

    /**
     * "Name <email>" options for the people in an audience.
     *
     * @param  Closure(Builder<Model>): Builder<Model>  $constrain
     * @return array<int, string>
     */
    private static function peopleOptions(string $audience, Closure $constrain): array
    {
        $query = app(CampaignSender::class)->tenantAudienceQuery($audience);

        if ($query === null) {
            return [];
        }

        return $constrain($query)
            ->get()
            ->mapWithKeys(fn (Model $person): array => [
                $person->getKey() => trim(($person->getAttribute(static::nameColumn($audience)) ?? '')." <{$person->getAttribute('email')}>"),
            ])
            ->all();
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    private static function applyPersonSearch(Builder $query, string $audience, string $search): Builder
    {
        $term = '%'.mb_strtolower($search).'%';

        return $query->where(fn (Builder $query): Builder => $query
            ->whereRaw('lower('.static::nameColumn($audience).') like ?', [$term])
            ->orWhereRaw('lower(email) like ?', [$term]));
    }

    private static function nameColumn(string $audience): string
    {
        return $audience === 'staff' ? 'name' : 'full_name';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns(static::campaignColumns(EmailCampaign::OWNER_TENANT))
            ->defaultSort('created_at', 'desc')
            ->recordActions(static::campaignActions());
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEmailCampaigns::route('/'),
            'create' => Pages\CreateEmailCampaign::route('/create'),
            'edit' => Pages\EditEmailCampaign::route('/{record}/edit'),
        ];
    }

    protected static function planFeature(): string
    {
        return PlanFeatures::EMAIL_CAMPAIGNS;
    }
}
