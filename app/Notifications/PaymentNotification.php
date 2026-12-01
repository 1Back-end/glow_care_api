<?php

namespace App\Notifications;

use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

class PaymentNotification extends Notification implements ShouldBroadcastNow
{
    public function __construct(
        protected string $actionMessage,
        protected Payment $payment,
        protected ?Invoice $invoice = null
    ) {
        $this->payment->loadMissing(['regulation_methods', 'cashRegister']);
        $this->invoice ??= $this->payment->invoice;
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
        $invoiceRef = $this->invoice?->facture?->reference
            ?? $this->invoice?->code
            ?? $this->invoice?->uuid
            ?? null;

        return [
            'title'               => 'Notification paiement',
            'type'                => 'payment',
            'message'             => $this->actionMessage,
            'payment_uuid'        => $this->payment->uuid ?? null,
            'invoice_uuid'        => $this->invoice?->uuid ?? $this->payment->invoices_uuid ?? null,
            'invoice_reference'   => $invoiceRef,
            'amount'              => $this->payment->amount ?? null,
            'payment_method_name' => $this->payment->regulation_methods?->name ?? null,
            'cash_register_name'  => $this->payment->cashRegister?->name ?? null,
            'status'              => $this->payment->status ?? null,
            'time'                => now()->toDateTimeString(),
        ];
    }
}
