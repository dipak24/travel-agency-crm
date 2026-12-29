<?php

namespace App\Filament\Concerns;

use App\Filament\Forms\Components\ContentEditor;
use App\Services\Mail\EmailTemplates;
use App\Support\EmailDesign;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * The "Email design" part of an Email Settings page, shared by the tenant and admin panels:
 * header design, header and footer wording, and footer social links (see App\Support\EmailDesign).
 */
trait ConfiguresEmailDesign
{
    /**
     * @param  bool  $forTenant  a tenant's settings (EmailDesign::TENANT_TAGS) or the platform's
     */
    protected function emailDesignSection(bool $forTenant, string $appliesTo): Section
    {
        $tags = collect($forTenant ? EmailDesign::TENANT_TAGS : EmailDesign::PLATFORM_TAGS)
            ->map(fn (string $tag): string => '<code>{{ '.e($tag).' }}</code>')
            ->implode(' ');

        return Section::make('Email design')
            ->key('email-design')
            ->description("Applied automatically to {$appliesTo}, whether or not the SMTP settings above are enabled. Everything uses your brand colour. Use Preview on an email template to see the result.")
            ->headerActions([
                Action::make('insertSample')
                    ->label('Insert sample wording')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription('Replace the header and footer text with sample wording you can edit? Nothing is saved until you press Save.')
                    ->action(function (Set $set) use ($forTenant): void {
                        foreach (EmailDesign::sample($forTenant) as $field => $html) {
                            $set($field, $html);
                        }
                    }),
            ])
            ->schema([
                Placeholder::make('design_merge_tags')
                    ->label('Available merge tags')
                    ->content(new HtmlString("Type these anywhere in the header or footer text. They also work in every email template: {$tags}")),
                Select::make('header_style')
                    ->label('Header design')
                    ->options(EmailDesign::HEADER_STYLES)
                    ->default(EmailDesign::HEADER_SIMPLE)
                    ->selectablePlaceholder(false)
                    ->required()
                    ->info('Banner and Centred show your logo, or your name when no logo is uploaded.'),
                ContentEditor::make('email_header', links: true)->limit(5000)
                    ->label('Header text')
                    ->info('Optional. Replaces the name line in the Simple design; shown under the logo or name in the others.'),
                ContentEditor::make('email_footer', links: true)->limit(5000)
                    ->label('Footer text')
                    ->info('Optional. Replaces the contact details shown by default under your name.'),
                Fieldset::make('Social media links')
                    ->schema(collect(EmailDesign::SOCIAL_NETWORKS)
                        ->map(fn (string $label, string $key): TextInput => TextInput::make("social_links.{$key}")
                            ->label($label)
                            ->url()
                            ->maxLength(255)
                            ->placeholder($key === 'whatsapp' ? 'https://wa.me/9779800000000' : "https://www.{$key}.com/yourpage"))
                        ->values()
                        ->all())
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function emailDesignState(?Model $settings): array
    {
        return [
            'header_style' => $settings?->header_style ?? EmailDesign::HEADER_SIMPLE,
            'email_header' => $settings?->email_header,
            'email_footer' => $settings?->email_footer,
            'social_links' => [
                ...array_fill_keys(array_keys(EmailDesign::SOCIAL_NETWORKS), null),
                ...EmailDesign::socialLinks($settings?->social_links),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{header_style: string, email_header: ?string, email_footer: ?string, social_links: array<string, string>}
     */
    protected function emailDesignAttributes(array $data): array
    {
        return [
            'header_style' => $data['header_style'],
            'email_header' => EmailTemplates::blankToNull($data['email_header']),
            'email_footer' => EmailTemplates::blankToNull($data['email_footer']),
            'social_links' => EmailDesign::socialLinks($data['social_links'] ?? []),
        ];
    }
}
