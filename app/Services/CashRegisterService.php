<?php

namespace App\Services;

use App\Enums\CashRegisterStatus;
use App\Models\CashRegister;
use App\Models\CashRegisterSession;
use App\Models\CashRegisterTransfer;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserEstablishment;
use App\Notifications\CashRegisterTransferNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CashRegisterService
{
    /**
     * Vérifie si la caisse est la caisse par défaut (code secret par défaut).
     */
    public function isDefault(CashRegister $cashRegister): bool
    {
        return (bool) ($cashRegister->is_default ?? false);
    }

    /**
     * Bloque toute opération si la caisse est marquée is_default = true.
     *
     * @throws ValidationException
     */
    public function ensureNotDefault(CashRegister $cashRegister): void
    {
        if ($this->isDefault($cashRegister)) {
            throw ValidationException::withMessages([
                'cash_register' => [
                    'Cette caisse utilise un code secret par défaut. Veuillez définir votre code secret personnel avant d\'effectuer cette opération.',
                ],
            ]);
        }
    }

    /**
     * Résout et normalise le statut de la caisse vers CashRegisterStatus.
     */
    public function resolveStatus(CashRegister $cashRegister): ?CashRegisterStatus
    {
        if ($cashRegister->status instanceof CashRegisterStatus) {
            return $cashRegister->status;
        }

        return CashRegisterStatus::tryFrom(strtolower(trim((string) $cashRegister->status)));
    }

    /**
     * Vérifie le code secret hashé de la caisse.
     */
    public function isValidSecretKey(CashRegister $cashRegister, string $secretKey): bool
    {
        $hashedKey = (string) $cashRegister->makeVisible('secret_key')->secret_key;

        if ($hashedKey === '') {
            return false;
        }

        return Hash::check($secretKey, $hashedKey);
    }

    /**
     * Définit ou modifie le code secret personnel de la caisse et passe is_default à false.
     *
     * @throws ValidationException
     */
    public function changeSecretKey(
        CashRegister $cashRegister,
        string $newSecretKey,
        ?string $currentSecretKey = null,
        ?int $userId = null
    ): CashRegister {
        if (!$this->isDefault($cashRegister)) {
            if ($currentSecretKey === null || trim($currentSecretKey) === '') {
                throw ValidationException::withMessages([
                    'current_secret_key' => ['Veuillez renseigner le code secret actuel.'],
                ]);
            }

            if (!$this->isValidSecretKey($cashRegister, $currentSecretKey)) {
                throw ValidationException::withMessages([
                    'current_secret_key' => ['Le code secret actuel est incorrect.'],
                ]);
            }
        }

        if (mb_strlen(trim($newSecretKey)) < 4) {
            throw ValidationException::withMessages([
                'secret_key' => ['Le nouveau code secret doit contenir au moins 4 caractères.'],
            ]);
        }

        return DB::transaction(function () use ($cashRegister, $newSecretKey, $userId) {
            $lockedRegister = CashRegister::where('uuid', $cashRegister->uuid)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedRegister->forceFill([
                'secret_key' => Hash::make($newSecretKey),
                'is_default' => false,
                'updated_by' => $userId ?? $lockedRegister->updated_by,
            ])->save();

            return $lockedRegister->fresh(['establishment', 'user']);
        });
    }

    /**
     * Réinitialise le code secret en cas d'oubli et remet is_default à true
     * (ou génère un nouveau code temporaire à personnaliser ensuite).
     *
     * @return array{cash_register: CashRegister, temporary_secret_key: string}
     */
    public function resetSecretKey(
        CashRegister $cashRegister,
        ?string $temporarySecretKey = null,
        ?int $userId = null
    ): array {
        $generatedKey = $temporarySecretKey ?: str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $updatedRegister = DB::transaction(function () use ($cashRegister, $generatedKey, $userId) {
            $lockedRegister = CashRegister::where('uuid', $cashRegister->uuid)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedRegister->forceFill([
                'secret_key' => Hash::make($generatedKey),
                'is_default' => true,
                'updated_by' => $userId ?? $lockedRegister->updated_by,
            ])->save();

            return $lockedRegister->fresh(['establishment', 'user']);
        });

        return [
            'cash_register'        => $updatedRegister,
            'temporary_secret_key' => $generatedKey,
        ];
    }

    /**
     * Vérifie si la caisse est active et ouverte pour facturer / encaisser.
     * Lève une ValidationException si ce n'est pas le cas.
     *
     * @throws ValidationException
     */
    public function ensureCanInvoice(?CashRegister $cashRegister): CashRegister
    {
        if (!$cashRegister || !$cashRegister->is_active) {
            throw ValidationException::withMessages([
                'cash_register' => ['Aucune caisse active n\'est associée pour effectuer une facturation.'],
            ]);
        }

        $this->ensureNotDefault($cashRegister);

        $status = $this->resolveStatus($cashRegister);

        if ($status === CashRegisterStatus::CLOSED) {
            throw ValidationException::withMessages([
                'cash_register' => ['La caisse est fermée. Veuillez l\'ouvrir avant de facturer.'],
            ]);
        }

        if ($status === CashRegisterStatus::PAUSED) {
            throw ValidationException::withMessages([
                'cash_register' => ['La caisse est actuellement en pause. Veuillez la reprendre avant de facturer.'],
            ]);
        }

        if ($status !== CashRegisterStatus::OPEN) {
            throw ValidationException::withMessages([
                'cash_register' => ['L\'état de la caisse ne permet pas d\'effectuer une facturation.'],
            ]);
        }

        return $cashRegister;
    }

    /**
     * Variante booléenne pratique pour les contrôles rapides (ex. UI / conditions).
     */
    public function canInvoice(?CashRegister $cashRegister): bool
    {
        if (!$cashRegister || !$cashRegister->is_active || $this->isDefault($cashRegister)) {
            return false;
        }

        return $this->resolveStatus($cashRegister) === CashRegisterStatus::OPEN;
    }

    /**
     * Ouvre une caisse et démarre une nouvelle session.
     *
     * @throws ValidationException
     */
    public function open(CashRegister $cashRegister, string $secretKey, ?int $userId): array
    {
        $this->ensureNotDefault($cashRegister);

        if (!$cashRegister->is_active) {
            throw ValidationException::withMessages([
                'cash_register' => ['Cette caisse est inactive.'],
            ]);
        }

        if (!$this->isValidSecretKey($cashRegister, $secretKey)) {
            throw ValidationException::withMessages([
                'secret_key' => ['Code secret incorrect.'],
            ]);
        }

        $status = $this->resolveStatus($cashRegister);

        if ($status === CashRegisterStatus::OPEN) {
            throw ValidationException::withMessages([
                'status' => ['Cette caisse est déjà ouverte.'],
            ]);
        }

        $now = now();
        $openingBalance = (float) ($cashRegister->current_balance ?? $cashRegister->initial_balance ?? 0);

        $session = DB::transaction(function () use ($cashRegister, $openingBalance, $userId, $now) {
            CashRegisterSession::where('cash_register_uuid', $cashRegister->uuid)
                ->whereIn('status', [
                    CashRegisterStatus::OPEN->value,
                    CashRegisterStatus::PAUSED->value,
                ])
                ->update([
                    'status'     => CashRegisterStatus::CLOSED->value,
                    'closed_at'  => $now,
                    'closed_by'  => $userId,
                    'updated_by' => $userId,
                ]);

            $createdSession = CashRegisterSession::create([
                'cash_register_uuid' => $cashRegister->uuid,
                'establishment_uuid' => $cashRegister->establishment_uuid,
                'user_id'            => $userId,
                'status'             => CashRegisterStatus::OPEN->value,
                'opening_balance'    => $openingBalance,
                'opened_at'          => $now,
                'opened_by'          => $userId,
                'created_by'         => $userId,
                'updated_by'         => $userId,
            ]);

            $cashRegister->update([
                'status'          => CashRegisterStatus::OPEN,
                'current_balance' => $openingBalance,
                'updated_by'      => $userId,
            ]);

            return $createdSession;
        });

        return [
            'cash_register' => $cashRegister->fresh(['establishment', 'user']),
            'session'       => $session,
        ];
    }

    /**
     * Met la caisse en pause (uniquement si elle est OPEN).
     *
     * @throws ValidationException
     */
    public function pause(CashRegister $cashRegister, ?int $userId): array
    {
        $this->ensureNotDefault($cashRegister);

        if (!$cashRegister->is_active) {
            throw ValidationException::withMessages([
                'cash_register' => ['Cette caisse est inactive.'],
            ]);
        }

        $status = $this->resolveStatus($cashRegister);

        if ($status !== CashRegisterStatus::OPEN) {
            throw ValidationException::withMessages([
                'status' => ['Seule une caisse ouverte peut être mise en pause.'],
            ]);
        }

        $now = now();

        DB::transaction(function () use ($cashRegister, $userId, $now) {
            CashRegisterSession::where('cash_register_uuid', $cashRegister->uuid)
                ->where('status', CashRegisterStatus::OPEN->value)
                ->latest('opened_at')
                ->limit(1)
                ->update([
                    'status'     => CashRegisterStatus::PAUSED->value,
                    'paused_at'  => $now,
                    'updated_by' => $userId,
                ]);

            $cashRegister->update([
                'status'     => CashRegisterStatus::PAUSED,
                'updated_by' => $userId,
            ]);
        });

        $activeSession = CashRegisterSession::where('cash_register_uuid', $cashRegister->uuid)
            ->latest('opened_at')
            ->first();

        return [
            'cash_register' => $cashRegister->fresh(['establishment', 'user']),
            'session'       => $activeSession,
        ];
    }

    /**
     * Reprend la caisse (uniquement si elle est PAUSED).
     *
     * @throws ValidationException
     */
    public function resume(CashRegister $cashRegister, string $secretKey, ?int $userId): array
    {
        $this->ensureNotDefault($cashRegister);

        if (!$cashRegister->is_active) {
            throw ValidationException::withMessages([
                'cash_register' => ['Cette caisse est inactive.'],
            ]);
        }

        if (!$this->isValidSecretKey($cashRegister, $secretKey)) {
            throw ValidationException::withMessages([
                'secret_key' => ['Code secret incorrect.'],
            ]);
        }

        $status = $this->resolveStatus($cashRegister);

        if ($status !== CashRegisterStatus::PAUSED) {
            throw ValidationException::withMessages([
                'status' => ['Seule une caisse en pause peut être reprise.'],
            ]);
        }

        $now = now();

        DB::transaction(function () use ($cashRegister, $userId, $now) {
            CashRegisterSession::where('cash_register_uuid', $cashRegister->uuid)
                ->where('status', CashRegisterStatus::PAUSED->value)
                ->latest('opened_at')
                ->limit(1)
                ->update([
                    'status'     => CashRegisterStatus::OPEN->value,
                    'resumed_at' => $now,
                    'updated_by' => $userId,
                ]);

            $cashRegister->update([
                'status'     => CashRegisterStatus::OPEN,
                'updated_by' => $userId,
            ]);
        });

        $activeSession = CashRegisterSession::where('cash_register_uuid', $cashRegister->uuid)
            ->latest('opened_at')
            ->first();

        return [
            'cash_register' => $cashRegister->fresh(['establishment', 'user']),
            'session'       => $activeSession,
        ];
    }

    /**
     * Clôture la caisse et la session active (uniquement si elle n'est pas déjà CLOSED).
     *
     * @throws ValidationException
     */
    public function close(CashRegister $cashRegister, string $secretKey, ?int $userId): array
    {
        $this->ensureNotDefault($cashRegister);

        if (!$cashRegister->is_active) {
            throw ValidationException::withMessages([
                'cash_register' => ['Cette caisse est inactive.'],
            ]);
        }

        if (!$this->isValidSecretKey($cashRegister, $secretKey)) {
            throw ValidationException::withMessages([
                'secret_key' => ['Code secret incorrect.'],
            ]);
        }

        $status = $this->resolveStatus($cashRegister);

        if ($status === CashRegisterStatus::CLOSED) {
            throw ValidationException::withMessages([
                'status' => ['Cette caisse est déjà fermée.'],
            ]);
        }

        $now = now();
        $transfer = null;
        $transaction = null;

        $session = DB::transaction(function () use ($cashRegister, $userId, $now, &$transfer, &$transaction) {
            $lockedRegister = CashRegister::where('uuid', $cashRegister->uuid)
                ->lockForUpdate()
                ->firstOrFail();

            if ($this->isDefault($lockedRegister)) {
                throw ValidationException::withMessages([
                    'cash_register' => [
                        'Cette caisse utilise un code secret par défaut. Veuillez définir votre code secret personnel avant d\'effectuer cette opération.',
                    ],
                ]);
            }

            $currentStatus = $this->resolveStatus($lockedRegister);
            if ($currentStatus === CashRegisterStatus::CLOSED) {
                throw ValidationException::withMessages([
                    'status' => ['Cette caisse est déjà fermée.'],
                ]);
            }

            $activeSession = CashRegisterSession::where('cash_register_uuid', $lockedRegister->uuid)
                ->whereIn('status', [
                    CashRegisterStatus::OPEN->value,
                    CashRegisterStatus::PAUSED->value,
                ])
                ->latest('opened_at')
                ->lockForUpdate()
                ->first();

            $balance = (float) ($lockedRegister->current_balance ?? 0);

            if ($activeSession) {
                $activeSession->update([
                    'status'                 => CashRegisterStatus::CLOSED->value,
                    'expected_closing_balance' => $balance,
                    'closing_balance'        => $balance,
                    'difference'             => 0,
                    'closed_at'              => $now,
                    'closed_by'              => $userId,
                    'updated_by'             => $userId,
                ]);
            }

            if ($balance > 0) {
                $transfer = CashRegisterTransfer::create([
                    'establishment_uuid'         => $lockedRegister->establishment_uuid,
                    'cash_register_uuid'         => $lockedRegister->uuid,
                    'cash_register_session_uuid' => $activeSession?->uuid,
                    'amount'                     => $balance,
                    'status'                     => 'pending',
                    'user_id'                    => $activeSession?->user_id ?? $lockedRegister->user_id ?? $userId,
                    'created_by'                 => $userId,
                    'updated_by'                 => $userId,
                ]);

                $transaction = Transaction::create([
                    'type'                    => 'transfer',
                    'label'                   => "Transfert de fonds ({$transfer->code}) - Caisse {$lockedRegister->name}",
                    'regulation_methods_uuid' => $lockedRegister->regulation_methods_uuid ?? $activeSession?->regulation_methods_uuid ?? null,
                    'establishment_uuid'      => $lockedRegister->establishment_uuid,
                    'user_id'                 => $activeSession?->user_id ?? $lockedRegister->user_id ?? $userId,
                    'created_by'              => $userId,
                    'updated_by'              => $userId,
                    'amount'                  => $balance,
                    'transaction_date'        => $now,
                    'status'                  => 'pending',
                    'transactionable_type'    => CashRegisterTransfer::class,
                    'transactionable_id'      => $transfer->uuid,
                ]);

                $users = User::whereIn(
                    'id',
                    UserEstablishment::where('establishment_uuid', $lockedRegister->establishment_uuid)->select('user_id')
                )->get();

                if ($users->isNotEmpty()) {
                    $amountFormatted = number_format($balance, 2, ',', ' ');
                    $message = "Nouveau transfert de fonds ({$transfer->code}) d'un montant de {$amountFormatted} depuis la caisse {$lockedRegister->name}.";

                    Notification::send($users, new CashRegisterTransferNotification($message, $transfer));
                }
            }

            $lockedRegister->update([
                'current_balance' => 0,
                'status'          => CashRegisterStatus::CLOSED,
                'updated_by'      => $userId,
            ]);

            return $activeSession?->fresh();
        });

        return [
            'cash_register' => $cashRegister->fresh(['establishment', 'user']),
            'session'       => $session,
            'transfer'      => $transfer?->fresh(['user']),
            'transaction'   => $transaction?->fresh(),
        ];
    }

    /**
     * Incrémente le solde de la caisse et de sa session active du jour.
     * Refuse toute opération si la caisse est par défaut, en pause, fermée ou d'un autre jour.
     *
     * @throws ValidationException
     */
    public function incrementBalance(CashRegister $cashRegister, float $amount, ?int $userId = null): array
    {
        $this->ensureNotDefault($cashRegister);

        $registerStatus = $this->resolveStatus($cashRegister);

        if ($registerStatus === CashRegisterStatus::PAUSED) {
            throw ValidationException::withMessages([
                'cash_register' => ['La caisse est en pause et ne peut pas encaisser d\'argent. Veuillez la reprendre.'],
            ]);
        }

        if ($registerStatus !== CashRegisterStatus::OPEN) {
            throw ValidationException::withMessages([
                'cash_register' => ['La caisse n\'est pas ouverte et ne peut pas encaisser d\'argent.'],
            ]);
        }

        $activeSession = CashRegisterSession::where('cash_register_uuid', $cashRegister->uuid)
            ->whereIn('status', [
                CashRegisterStatus::OPEN->value,
                CashRegisterStatus::PAUSED->value,
            ])
            ->latest('opened_at')
            ->first();

        if ($activeSession && $activeSession->opened_at && !$activeSession->opened_at->isToday()) {
            throw ValidationException::withMessages([
                'cash_register' => ['La session active de cette caisse date d\'un jour précédent. Veuillez la clôturer et ouvrir une session du jour.'],
            ]);
        }

        $sessionStatus = $activeSession?->status instanceof CashRegisterStatus
            ? $activeSession->status
            : CashRegisterStatus::tryFrom(strtolower(trim((string) ($activeSession?->status ?? ''))));

        if ($sessionStatus === CashRegisterStatus::PAUSED) {
            throw ValidationException::withMessages([
                'cash_register' => ['La session de caisse est en pause et ne peut pas encaisser d\'argent.'],
            ]);
        }

        if ($amount <= 0) {
            return [
                'cash_register' => $cashRegister->fresh(['establishment', 'user']),
                'session'       => $activeSession,
            ];
        }

        $updatedSession = DB::transaction(function () use ($cashRegister, $amount, $userId) {
            $lockedRegister = CashRegister::where('uuid', $cashRegister->uuid)
                ->lockForUpdate()
                ->firstOrFail();

            if ($this->isDefault($lockedRegister) || $this->resolveStatus($lockedRegister) !== CashRegisterStatus::OPEN) {
                throw ValidationException::withMessages([
                    'cash_register' => ['La caisse n\'est pas ouverte ou utilise encore un code secret par défaut.'],
                ]);
            }

            $lockedRegister->increment('current_balance', $amount);

            if ($userId !== null) {
                $lockedRegister->update(['updated_by' => $userId]);
            }

            $session = CashRegisterSession::where('cash_register_uuid', $lockedRegister->uuid)
                ->whereDate('opened_at', today())
                ->where('status', CashRegisterStatus::OPEN->value)
                ->latest('opened_at')
                ->lockForUpdate()
                ->first();

            if ($session) {
                $baseExpected = (float) ($session->expected_closing_balance ?? $session->opening_balance ?? 0);
                $sessionUpdates = [
                    'expected_closing_balance' => $baseExpected + $amount,
                ];
                if ($userId !== null) {
                    $sessionUpdates['updated_by'] = $userId;
                }
                $session->update($sessionUpdates);
            }

            return $session?->fresh();
        });

        return [
            'cash_register' => $cashRegister->fresh(['establishment', 'user']),
            'session'       => $updatedSession,
        ];
    }

    /**
     * Décrémente le solde de la caisse et de sa session active du jour.
     * Refuse toute opération si la caisse est par défaut, en pause, fermée ou d'un autre jour.
     *
     * @throws ValidationException
     */
    public function decrementBalance(
        CashRegister $cashRegister,
        float $amount,
        ?int $userId = null,
        bool $allowNegativeBalance = false
    ): array {
        $this->ensureNotDefault($cashRegister);

        $registerStatus = $this->resolveStatus($cashRegister);

        if ($registerStatus === CashRegisterStatus::PAUSED) {
            throw ValidationException::withMessages([
                'cash_register' => ['La caisse est en pause et ne peut pas effectuer d\'opération. Veuillez la reprendre.'],
            ]);
        }

        if ($registerStatus !== CashRegisterStatus::OPEN) {
            throw ValidationException::withMessages([
                'cash_register' => ['La caisse n\'est pas ouverte et ne peut pas effectuer d\'opération.'],
            ]);
        }

        $activeSession = CashRegisterSession::where('cash_register_uuid', $cashRegister->uuid)
            ->whereIn('status', [
                CashRegisterStatus::OPEN->value,
                CashRegisterStatus::PAUSED->value,
            ])
            ->latest('opened_at')
            ->first();

        if ($activeSession && $activeSession->opened_at && !$activeSession->opened_at->isToday()) {
            throw ValidationException::withMessages([
                'cash_register' => ['La session active de cette caisse date d\'un jour précédent. Veuillez la clôturer et ouvrir une session du jour.'],
            ]);
        }

        $sessionStatus = $activeSession?->status instanceof CashRegisterStatus
            ? $activeSession->status
            : CashRegisterStatus::tryFrom(strtolower(trim((string) ($activeSession?->status ?? ''))));

        if ($sessionStatus === CashRegisterStatus::PAUSED) {
            throw ValidationException::withMessages([
                'cash_register' => ['La session de caisse est en pause et ne peut pas effectuer d\'opération.'],
            ]);
        }

        if ($amount <= 0) {
            return [
                'cash_register' => $cashRegister->fresh(['establishment', 'user']),
                'session'       => $activeSession,
            ];
        }

        $updatedSession = DB::transaction(function () use ($cashRegister, $amount, $userId, $allowNegativeBalance) {
            $lockedRegister = CashRegister::where('uuid', $cashRegister->uuid)
                ->lockForUpdate()
                ->firstOrFail();

            if ($this->isDefault($lockedRegister) || $this->resolveStatus($lockedRegister) !== CashRegisterStatus::OPEN) {
                throw ValidationException::withMessages([
                    'cash_register' => ['La caisse n\'est pas ouverte ou utilise encore un code secret par défaut.'],
                ]);
            }

            $currentBalance = (float) ($lockedRegister->current_balance ?? 0);

            if (!$allowNegativeBalance && $currentBalance < $amount) {
                throw ValidationException::withMessages([
                    'cash_register' => ['Le solde de la caisse est insuffisant pour effectuer ce décaissement.'],
                ]);
            }

            $lockedRegister->decrement('current_balance', $amount);

            if ($userId !== null) {
                $lockedRegister->update(['updated_by' => $userId]);
            }

            $session = CashRegisterSession::where('cash_register_uuid', $lockedRegister->uuid)
                ->whereDate('opened_at', today())
                ->where('status', CashRegisterStatus::OPEN->value)
                ->latest('opened_at')
                ->lockForUpdate()
                ->first();

            if ($session) {
                $baseExpected = (float) ($session->expected_closing_balance ?? $session->opening_balance ?? 0);
                $nextExpected = $allowNegativeBalance
                    ? ($baseExpected - $amount)
                    : max(0, $baseExpected - $amount);

                $sessionUpdates = [
                    'expected_closing_balance' => $nextExpected,
                ];
                if ($userId !== null) {
                    $sessionUpdates['updated_by'] = $userId;
                }
                $session->update($sessionUpdates);
            }

            return $session?->fresh();
        });

        return [
            'cash_register' => $cashRegister->fresh(['establishment', 'user']),
            'session'       => $updatedSession,
        ];
    }
}
