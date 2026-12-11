<?php

namespace App\Notifications;

use App\Models\Invoice;
use App\Notifications\Concerns\RendersEmailTemplate;
use App\Services\ManualPaymentLinks;
use App\Support\TransactionalEmailTypes;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ManualPaymentDetails extends Notification
{
    use Queueable, RendersEmailTemplate;

    public function __construct(public int $tenantId, public string $url, public ?Invoice $invoice = null) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->transactionalMail($this->tenantId, TransactionalEmailTypes::MANUAL_PAYMENT_DETAILS, [
            'customer_name' => $notifiable->full_name,
            'payment_summary' => app(ManualPaymentLinks::class)->summary($this->invoice),
            'action_url' => $this->url,
        ]);
    }
}
