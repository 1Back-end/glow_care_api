<?php

namespace App\Console\Commands;

use App\Models\Appointment;
use App\Models\User;
use App\Models\UserEstablishment;
use App\Notifications\AppointmentReminderNotification;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class SendUpcomingAppointmentNotifications extends Command
{
    protected $signature = 'appointments:notify-upcoming {--minutes=30}';
    protected $description = 'Notifier les utilisateurs d\'un établissement lorsqu\'un rendez-vous approche';

    public function handle(): int
    {
        $minutes = (int) $this->option('minutes');
        $now = Carbon::now();
        $windowStart = $now->copy();
        $windowEnd = $now->copy()->addMinutes($minutes);

        $appointments = Appointment::with(['client:uuid,full_name', 'prestation:uuid,name'])
            ->whereBetween('date_rdv', [$windowStart, $windowEnd])
            ->when(
                \Illuminate\Support\Facades\Schema::hasColumn('appointments', 'reminder_sent_at'),
                fn ($q) => $q->whereNull('reminder_sent_at')
            )
            ->get();

        if ($appointments->isEmpty()) {
            return self::SUCCESS;
        }

        $usersByEstablishment = [];

        foreach ($appointments as $appointment) {
            $establishmentUuid = $appointment->establishment_uuid;
            if (!$establishmentUuid) {
                continue;
            }

            if (!array_key_exists($establishmentUuid, $usersByEstablishment)) {
                $usersByEstablishment[$establishmentUuid] = User::whereIn(
                    'id',
                    UserEstablishment::where('establishment_uuid', $establishmentUuid)->select('user_id')
                )->get();
            }

            $users = $usersByEstablishment[$establishmentUuid];
            if ($users->isEmpty()) {
                continue;
            }

            $clientName = $appointment->client?->full_name ?? 'Client';
            $prestationName = $appointment->prestation?->name ? " ({$appointment->prestation->name})" : '';
            $heureRdv = Carbon::parse($appointment->date_rdv)->format('H:i');
            $message = "Rappel : rendez-vous avec {$clientName}{$prestationName} prévu à {$heureRdv}.";

            Notification::send($users, new AppointmentReminderNotification($message, $appointment));

            if (\Illuminate\Support\Facades\Schema::hasColumn('appointments', 'reminder_sent_at')) {
                $appointment->update(['reminder_sent_at' => now()]);
            }
        }

        return self::SUCCESS;
    }
}
