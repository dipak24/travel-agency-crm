<?php

namespace App\Filament\Concerns;

use App\Models\Tenant;
use App\Services\Mail\EmailTemplates;
use Filament\Actions\Action;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;

/**
 * Adds a "Preview" header action to an email template's create/edit page. It shows the email as
 * a recipient would get it — the sender's header and footer around the subject and body as
 * currently typed (saved or not), with sample values in place of the merge tags. Built from the
 * same layout data as a real send (EmailTemplates::layoutData), so the two always match.
 */
trait PreviewsEmailTemplate
{
    /**
     * The tenant the email would be sent as, or null for a platform email.
     */
    abstract protected function previewTenant(): ?Tenant;

    /**
     * @return array<int, string>
     */
    abstract protected function previewMergeTags(): array;

    protected function previewAction(): Action
    {
        return Action::make('preview')
            ->label('Preview')
            ->icon('heroicon-o-eye')
            ->color('gray')
            ->modalHeading('Email preview')
            ->modalDescription('Merge tags are filled with sample values. The header and footer come from Email Settings.')
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalContent(fn (): View => $this->previewContent())
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    private function previewContent(): View
    {
        // A snapshot rather than getState(): the preview must work on a half-filled form, and
        // it turns the rich editor's document back into the HTML that would be saved.
        $state = $this->form->getStateSnapshot();
        $templates = app(EmailTemplates::class);
        $tenant = $this->previewTenant();
        $sample = $this->previewMergeData($tenant);

        $rendered = $templates->render((string) ($state['subject'] ?? ''), (string) ($state['body_html'] ?? ''), $sample);

        return view('filament.emails.preview', [
            'subject' => $rendered['subject'],
            'email' => view('emails.templated', $templates->layoutData($rendered, $tenant, $sample['unsubscribe_url'] ?? null))->render(),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function previewMergeData(?Tenant $tenant): array
    {
        // The sender's own tags show their real values; everything else gets a readable sample.
        $senderTags = app(EmailTemplates::class)->senderTags($tenant);

        return collect($this->previewMergeTags())
            ->mapWithKeys(fn (string $tag): array => [$tag => match (true) {
                array_key_exists($tag, $senderTags) => $senderTags[$tag],
                $tag === 'app_name' => (string) config('app.name'),
                Str::endsWith($tag, '_url') => '#',
                Str::endsWith($tag, '_email') => 'name@example.com',
                default => Str::headline($tag),
            }])
            ->all();
    }
}
