<?php

namespace App\Mail;

use App\Models\Invoice;
use App\Models\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class InvoiceEmail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Invoice $invoice,
        public readonly Organization $organization,
    ) {
        // Queued only once the transaction that caused it has committed.
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Dot.Agents invoice {$this->invoice->invoice_number}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.invoice',
            text: 'emails.text.invoice',
            with: [
                'invoiceNumber' => $this->invoice->invoice_number,
                'orgName' => $this->organization->name,
                'amount' => number_format((float) $this->invoice->total, 2),
                'currency' => strtoupper($this->invoice->currency ?? 'USD'),
                'dueDate' => $this->invoice->due_date,
                'billingPeriod' => $this->invoice->billing_period_label ?? '',
                'invoiceUrl' => route('billing.index'),
                'lineItems' => collect($this->invoice->line_items ?? [])
                    ->map(fn ($item) => [
                        'description' => $item['description'] ?? 'Service',
                        'amount' => $item['amount'] ?? 0,
                    ])
                    ->all(),
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
