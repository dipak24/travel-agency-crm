<?php

namespace App\Notifications\Concerns;

use App\Models\Tenant;
use App\Services\Mail\EmailTemplates;
use App\Support\Money;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Builds a notification's MailMessage from an editable email template (see EmailTemplates),
 * wrapped in the shared tenant-branded layout (resources/views/emails/templated.blade.php) with
 * the sender's own header and footer from the Email Settings page.
 */
trait RendersEmailTemplate
{
    /**
     * @param  array<string, scalar|null>  $mergeData
     */
    protected function transactionalMail(?int $tenantId, string $typeKey, array $mergeData, ?string $unsubscribeUrl = null): MailMessage
    {
        $tenant = $tenantId === null ? null : Tenant::query()->find($tenantId);

        $templates = app(EmailTemplates::class);

        // The sender's own tags (name, address, phone...) work in every template; the email's
        // own values win when both define a tag.
        $rendered = $templates->renderTransactional($tenantId, $typeKey, [
            'tenant_name' => $tenant?->name ?? config('app.name'),
            ...($tenant === null ? [] : $templates->senderTags($tenant)),
            ...$mergeData,
        ]);

        return $this->renderedMail($rendered, $tenant, $unsubscribeUrl);
    }

    /**
     * A platform system email (App\Support\SystemEmailTypes), rendered from the Super Admin's
     * editable system template and sent under the platform's own name.
     *
     * @param  array<string, scalar|null>  $mergeData
     */
    protected function systemMail(string $typeKey, array $mergeData): MailMessage
    {
        $templates = app(EmailTemplates::class);

        $rendered = $templates->renderSystem($typeKey, [...$templates->senderTags(null), ...$mergeData]);

        return $this->renderedMail($rendered, null);
    }

    /**
     * @param  array{subject: string, html: string}  $rendered
     */
    protected function renderedMail(array $rendered, ?Tenant $tenant, ?string $unsubscribeUrl = null): MailMessage
    {
        return (new MailMessage)
            ->subject($rendered['subject'])
            ->view('emails.templated', app(EmailTemplates::class)->layoutData($rendered, $tenant, $unsubscribeUrl));
    }

    protected function formatMoney(int $minorUnits, ?string $currency): string
    {
        return Money::format($minorUnits, $currency ?? 'USD');
    }
}
