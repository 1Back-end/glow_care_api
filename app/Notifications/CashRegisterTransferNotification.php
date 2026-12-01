<?php

namespace App\Notifications;

use App\Models\CashRegisterTransfer;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

class CashRegisterTransferNotification extends Notification
{
    public function __construct(
        protected string $customMessage,
        protected CashRegisterTransfer $transfer
    ) {
        $this->transfer->loadMissing(['user', 'cashRegister']);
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
        return [
            'title'                      => 'Transfert de fonds de caisse',
            'kind'                       => 'cash_register_transfer',
            'message'                    => $this->customMessage,
            'transfer_uuid'              => $this->transfer->uuid ?? null,
            'transfer_code'              => $this->transfer->code ?? null,
            'establishment_uuid'         => $this->transfer->establishment_uuid ?? null,
            'cash_register_uuid'         => $this->transfer->cash_register_uuid ?? null,
            'cash_register_session_uuid' => $this->transfer->cash_register_session_uuid ?? null,
            'amount'                     => (float) ($this->transfer->amount ?? 0),
            'status'                     => $this->transfer->status ?? null,
            'user_name'                  => $this->transfer->user?->name ?? null,
            'time'                       => now()->toDateTimeString(),
        ];
    }
}
