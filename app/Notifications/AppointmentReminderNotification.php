<?php

namespace App\Notifications;

use App\Models\Appointment;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

class AppointmentReminderNotification extends Notification implements ShouldBroadcastNow
{
    public function __construct(
        protected string $actionMessage,
        protected Appointment $appointment
    ) {
        $this->appointment->loadMissing(['client', 'prestation']);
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
            'title'            => 'Rappel rendez-vous',
            'type'             => 'appointment',
            'message'          => $this->actionMessage,
            'appointment_uuid' => $this->appointment->uuid ?? null,
            'client_name'      => $this->appointment->client?->full_name ?? null,
            'prestation_name'  => $this->appointment->prestation?->name ?? null,
            'date_rdv'         => $this->appointment->date_rdv ?? null,
            'time'             => now()->toDateTimeString(),
        ];
    }
}
