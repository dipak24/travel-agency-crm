<?php

namespace App\Filament\Tenant\Resources\EmailTemplateResource\Pages;

use App\Filament\Concerns\PreviewsEmailTemplate;
use App\Filament\Tenant\Resources\EmailTemplateResource;
use App\Models\EmailTemplate;
use App\Models\Tenant;
use App\Services\Mail\EmailTemplates;
use App\Support\PlanFeatures;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;

/**
 * @property EmailTemplate $record
 */
class EditEmailTemplate extends EditRecord
{
    use PreviewsEmailTemplate;

    protected static string $resource = EmailTemplateResource::class;

    public function mount(int|string $record): void
    {
        abort_if(
            ! PlanFeatures::allowsCurrentTenant(PlanFeatures::CAMPAIGN_TEMPLATES)
                && EmailTemplate::query()->whereKey($record)->where('category', EmailTemplate::CATEGORY_MARKETING)->exists(),
            403,
            PlanFeatures::message(PlanFeatures::CAMPAIGN_TEMPLATES),
        );

        parent::mount($record);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Whitelisted server-side, not just hidden in the form: a transactional template's name,
        // status and type are fixed, so only its wording can change; category/type never can.
        $editable = $this->record->isTransactional()
            ? ['subject', 'body_html']
            : ['name', 'subject', 'body_html', 'status'];

        return [...Arr::only($data, $editable), 'updated_by' => auth('tenant')->id()];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->previewAction(),
            Action::make('resetToDefault')
                ->label('Reset to default wording')
                ->color('gray')
                ->visible(fn (): bool => $this->record->isTransactional())
                ->requiresConfirmation()
                ->modalDescription('Replace this template\'s subject and body with the platform default? Your edits will be lost.')
                ->action(function (): void {
                    app(EmailTemplates::class)->resetToDefault($this->record);
                    $this->fillForm();

                    Notification::make()->success()->title('Template reset to default')->send();
                }),
            DeleteAction::make(),
        ];
    }

    protected function previewTenant(): ?Tenant
    {
        return auth('tenant')->user()->tenant;
    }

    /**
     * @return array<int, string>
     */
    protected function previewMergeTags(): array
    {
        return EmailTemplateResource::mergeTagsFor($this->getRecord());
    }
}
