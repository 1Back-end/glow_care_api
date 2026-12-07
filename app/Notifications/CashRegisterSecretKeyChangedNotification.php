<?php

namespace App\Notifications;

use App\Models\CashRegister;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

class CashRegisterSecretKeyChangedNotification extends Notification
{
    public function __construct(
        protected string $actionMessage,
        protected CashRegister $cashRegister
    ) {
        $this->cashRegister->loadMissing(['user', 'establishment']);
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
            'title'              => 'Code secret caisse modifié',
            'type'               => 'cash_register_secret_key_changed',
            'message'            => $this->actionMessage,
            'cash_register_uuid' => $this->cashRegister->uuid ?? null,
            'cash_register_name' => $this->cashRegister->name ?? null,
            'cash_register_code' => $this->cashRegister->code ?? null,
            'is_default'         => (bool) ($this->cashRegister->is_default ?? false),
            'time'               => now()->toDateTimeString(),
        ];
    }
}
