<?php

namespace App\Notifications;

use App\Models\Expense;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

class ExpenseNotification extends Notification
{
    public function __construct(
        protected string $actionMessage,
        protected Expense $expense
    ) {
        $this->expense->loadMissing(['category', 'creator']);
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
        $status = $this->expense->status?->value ?? $this->expense->status;

        return [
            'title'          => $this->expense->label ?: 'Notification dépense',
            'type'           => 'expense',
            'message'        => $this->actionMessage,
            'expense_uuid'   => $this->expense->uuid ?? null,
            'expense_code'   => $this->expense->code ?? null,
            'amount'         => $this->expense->amount ?? null,
            'expense_date'   => $this->expense->expense_date?->toDateString() ?? null,
            'status'         => $status,
            'category_name'  => $this->expense->category?->name ?? null,
            'creator_name'   => $this->expense->creator?->nom_utilisateur ?? null,
            'time'           => now()->toDateTimeString(),
        ];
    }
}
