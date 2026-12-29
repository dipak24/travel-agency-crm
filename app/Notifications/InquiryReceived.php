<?php

namespace App\Notifications;

use App\Filament\Tenant\Resources\LeadResource;
use App\Models\Lead;
use App\Notifications\Concerns\RendersEmailTemplate;
use App\Support\AgencySubdomain;
use App\Support\TransactionalEmailTypes;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the agency about a new lead from its website. Sent through App\Services\AgencyAlert.
 */
class InquiryReceived extends Notification
{
    use Queueable, RendersEmailTemplate;

    public function __construct(public Lead $lead) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $lead = $this->lead;

        return $this->transactionalMail($lead->tenant_id, TransactionalEmailTypes::INQUIRY_TO_STAFF, [
            'lead_name' => $lead->contactName(),
            'lead_email' => $lead->email ?? '—',
            'lead_mobile' => $lead->formattedPhone('mobile') ?? '—',
            'lead_source' => $lead->source ?? '—',
            'destination' => $lead->destination ?? 'Not set',
            'pax_count' => $lead->pax_count,
            'lead_url' => AgencySubdomain::within($lead->tenant, fn (): string => LeadResource::getUrl('edit', ['record' => $lead], panel: 'tenant')),
        ]);
    }
}
