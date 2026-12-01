<?php

namespace App\Notifications;

use App\Mail\InvoiceEmail;
use App\Mail\PaymentFailedEmail;
use App\Mail\SubscriptionCancelledEmail;
use App\Mail\TrialEndingEmail;
use App\Models\Invoice;
use App\Models\Organization;
use App\Notifications\Channels\PlatformChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BillingNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $billingEvent,
        private readonly Organization $organization,
        private readonly ?Invoice $invoice = null,
        private readonly array $context = [],
    ) {
        $this->onQueue('billing');
        // Sent only once the change that caused it has committed (not the queue connection's after_commit, which run dispatch relies on).
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return match ($this->billingEvent) {
            'invoice_created', 'payment_failed', 'trial_ending', 'subscription_cancelled' => ['mail', PlatformChannel::class],
            default => [PlatformChannel::class],
        };
    }

    public function toMail(object $notifiable): mixed
    {
        $email = $notifiable->routeNotificationFor('mail', $this) ?? $notifiable->email;

        return match ($this->billingEvent) {
            'invoice_created' => $this->invoice
                ? (new InvoiceEmail($this->invoice, $this->organization))->to($email)
                : $this->genericMail(),
            'payment_failed' => (new PaymentFailedEmail($this->organization))->to($email),
            'trial_ending' => (new TrialEndingEmail(
                $this->organization,
                $this->context['trial_ends_at'] ?? null,
            ))->to($email),
            'subscription_cancelled' => (new SubscriptionCancelledEmail($this->organization))->to($email),
            default => $this->genericMail(),
        };
    }

    private function genericMail(): MailMessage
    {
        return (new MailMessage)
            ->subject($this->resolveSubject())
            ->line($this->resolveBody())
            ->action('Open billing', route('billing.index'));
    }

    public function toPlatform(object $notifiable): PlatformMessage
    {
        return new PlatformMessage(
            organizationId: $this->organization->id,
            type: 'billing',
            title: $this->resolveSubject(),
            body: $this->resolveBody(),
            severity: $this->billingEvent === 'payment_failed' ? 'high' : 'info',
            actionUrl: route('billing.index', absolute: false),
            actionLabel: 'Open billing',
            data: ['billing_event' => $this->billingEvent, 'invoice_id' => $this->invoice?->id],
        );
    }

    private function resolveSubject(): string
    {
        return match ($this->billingEvent) {
            'payment_failed' => 'Payment failed for Dot.Agents',
            'trial_ending' => 'Your Dot.Agents trial ends soon',
            'subscription_cancelled' => 'Your Dot.Agents subscription is cancelled',
            default => 'Billing update for Dot.Agents',
        };
    }

    private function resolveBody(): string
    {
        return match ($this->billingEvent) {
            'payment_failed' => "We couldn't process your payment for {$this->organization->name}. Please update your payment method.",
            'trial_ending' => "Your free trial for {$this->organization->name} is ending soon. Upgrade to continue using your AI workforce.",
            'subscription_cancelled' => "Your subscription for {$this->organization->name} has been cancelled.",
            default => "A billing update is available for {$this->organization->name}.",
        };
    }
}
