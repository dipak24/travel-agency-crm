<?php

namespace App\Filament\Tenant\Resources;

use App\Filament\Forms\Components\ContentEditor;
use App\Filament\Tenant\Resources\EmailTemplateResource\Pages;
use App\Models\EmailTemplate;
use App\Support\EmailDesign;
use App\Support\PlanFeatures;
use App\Support\StatusColor;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * A tenant's email templates. Transactional templates (portal invites, booking updates, reminders,
 * ...) are seeded one per type and can only be edited or reset; marketing templates are created
 * freely and used by EmailCampaignResource.
 */
class EmailTemplateResource extends Resource
{
    protected static ?string $model = EmailTemplate::class;

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-document-text';

    protected static UnitEnum|string|null $navigationGroup = 'Communication';

    protected static ?int $navigationSort = 1;

    /**
     * Merge tags every marketing template can use (see CampaignSender).
     */
    public const MARKETING_MERGE_TAGS = ['recipient_name', 'recipient_email', 'tenant_name', 'unsubscribe_url'];

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Template')
                ->schema([
                    Placeholder::make('merge_tags')
                        ->label('Available merge tags')
                        ->content(fn (?EmailTemplate $record): HtmlString => static::mergeTagHelp($record))
                        ->columnSpanFull(),
                    TextInput::make('name')
                        ->required()
                        ->maxLength(255)
                        ->disabled(fn (?EmailTemplate $record): bool => (bool) $record?->isTransactional()),
                    // Transactional emails are always on — only their wording is editable.
                    Select::make('status')
                        ->options(['active' => 'Active', 'draft' => 'Draft', 'archived' => 'Archived'])
                        ->info('Only active templates can be picked for a campaign.')
                        ->default('draft')
                        ->required()
                        ->hidden(fn (?EmailTemplate $record): bool => (bool) $record?->isTransactional()),
                    TextInput::make('subject')
                        ->required()
                        ->maxLength(255)
                        ->columnSpanFull(),
                    ContentEditor::make('body_html', links: true)->limit(50000)
                        ->label('Body')
                        ->required(),
                ])
                ->columns(2)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // Hides campaign templates from a plan without them; transactional emails always show.
            ->modifyQueryUsing(fn (Builder $query): Builder => PlanFeatures::allowsCurrentTenant(PlanFeatures::CAMPAIGN_TEMPLATES)
                ? $query
                : $query->where('category', EmailTemplate::CATEGORY_TRANSACTIONAL))
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->description(fn (EmailTemplate $record): ?string => $record->isLockedByRunningCampaign()
                        ? 'Locked — used by a scheduled or sending campaign'
                        : null),
                TextColumn::make('subject')->limit(60)->searchable(),
                TextColumn::make('status')
                    ->visible(fn ($livewire): bool => ($livewire->activeTab ?? null) === 'marketing')
                    ->badge()
                    ->color(fn (string $state): string => StatusColor::for($state)),
                TextColumn::make('updated_at')->since()->sortable(),
            ])
            ->defaultSort('name')
            ->recordActions([
                ActionGroup::make([EditAction::make(), DeleteAction::make()]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEmailTemplates::route('/'),
            'create' => Pages\CreateEmailTemplate::route('/create'),
            'edit' => Pages\EditEmailTemplate::route('/{record}/edit'),
        ];
    }

    /**
     * The merge tags a template may use: its type's own for a transactional template, the
     * campaign ones for a marketing template (including one not saved yet).
     *
     * @return array<int, string>
     */
    public static function mergeTagsFor(?EmailTemplate $record): array
    {
        $tags = $record?->isTransactional()
            ? ($record->type?->available_merge_tags ?? [])
            : self::MARKETING_MERGE_TAGS;

        // The agency's own details work in every template, as in the header and footer.
        return array_values(array_unique([...$tags, ...EmailDesign::TENANT_TAGS]));
    }

    private static function mergeTagHelp(?EmailTemplate $record): HtmlString
    {
        $list = collect(static::mergeTagsFor($record))->map(fn (string $tag): string => '<code>{{ '.e($tag).' }}</code>')->implode(' ');
        $description = $record?->type?->description ? e($record->type->description).'<br>' : '';

        return new HtmlString("{$description}Type these anywhere in the subject or body: {$list}");
    }
}
