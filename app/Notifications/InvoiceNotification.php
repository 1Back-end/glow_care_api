<?php

namespace App\Notifications;

use App\Models\Invoice;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

class InvoiceNotification extends Notification implements ShouldBroadcastNow
{
    public function __construct(
        protected string $actionMessage,
        protected Invoice $invoice
    ) {
        $this->invoice->loadMissing(['client', 'facture']);
    }

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toDatabase(object $notifiable): array
    {
        return $this->payload();
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return (new BroadcastMessage($this->payload()))->onConnection('sync');
    }

    private function payload(): array
    {
        $reference = $this->invoice->facture?->reference
            ?? $this->invoice->code
            ?? $this->invoice->uuid;

        return [
            'title'             => 'Notification facture',
            'type'              => 'invoice',
            'message'           => $this->actionMessage,
            'invoice_uuid'      => $this->invoice->uuid ?? null,
            'invoice_reference' => $reference,
            'amount'            => $this->invoice->total_amount ?? $this->invoice->amount ?? null,
            'client_name'       => $this->invoice->client?->full_name ?? null,
            'status'            => $this->invoice->regulated ?? null,
            'time'              => now()->toDateTimeString(),
        ];
    }
}
