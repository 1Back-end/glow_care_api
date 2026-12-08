<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\CashRegisterStatus;
use App\Enums\CashRegisterType;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCashRegisterRequest;
use App\Models\CashRegister;
use App\Models\CashRegisterSession;
use App\Models\User;
use App\Models\UserEstablishment;
use App\Notifications\CashRegisterSecretKeyChangedNotification;
use App\Notifications\CashRegisterSecretKeyResetNotification;
use App\Services\CashRegisterService;
use App\Services\EstablishmentAccessService;
use App\Services\LicenseService;
use App\Services\UserAuthorizationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * @permission_category Gestion des caisses
 */
class CashRegisterController extends Controller
{
    protected LicenseService $licenseService;
    protected UserAuthorizationService $authService;
    protected EstablishmentAccessService $establishmentAccessService;
    protected  CashRegisterService $cashRegisterService;

    public function __construct(
        LicenseService $licenseService,
        UserAuthorizationService $authService,
        EstablishmentAccessService $establishmentAccessService,
        CashRegisterService $cashRegisterService
    ) {
        $this->licenseService = $licenseService;
        $this->authService = $authService;
        $this->establishmentAccessService = $establishmentAccessService;
        $this->cashRegisterService = $cashRegisterService;
    }

    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission CashRegisterController::index
     * @permission_desc Afficher la liste des caisses
     * @is_client true
     * @is_super_admin true
     */
    public function index(Request $request)
    {
        $perPage = $request->input('limit', 25);
        $page = $request->input('page', 1);
        $currentUser = auth()->user();
        $establishmentUuid = $request->header('X-Establishment-Uuid');

        $query = CashRegister::with([
            'establishment:uuid,name',
            'user:id,nom_utilisateur',
            'creator:id,nom_utilisateur',
            'updater:id,nom_utilisateur'
        ])
            ->visibleTo($currentUser)
            ->when($establishmentUuid, function ($q) use ($establishmentUuid) {
                $q->where('establishment_uuid', $establishmentUuid);
            })
            ->when(!$currentUser?->is_super_admin, function ($q) use ($currentUser) {
                $userEstablishmentUuids = UserEstablishment::where('user_id', $currentUser->id)
                    ->pluck('establishment_uuid');
                $q->whereIn('establishment_uuid', $userEstablishmentUuids);
            })
            ->when($request->has('is_active'), function ($query) use ($request) {
                $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
            })
            ->when($request->filled('type'), function ($query) use ($request) {
                $query->where('type', $request->input('type'));
            })
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('status', $request->input('status'));
            });

        if ($search = trim((string) $request->input('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($userQuery) use ($search) {
                        $userQuery->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        $cashRegisters = $query->orderBy('name', 'asc')
            ->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'status'       => true,
            'data'         => $cashRegisters->items(),
            'current_page' => $cashRegisters->currentPage(),
            'last_page'    => $cashRegisters->lastPage(),
            'total'        => $cashRegisters->total(),
        ]);
    }

    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission CashRegisterController::store
     * @permission_desc Créer une caisse
     * @is_client true
     * @is_super_admin true
     */
    public function store(Request $request, LicenseService $licenseService): JsonResponse
    {
        if ($errorResponse = $licenseService->validateActiveLicense($request)) {
            return $errorResponse;
        }

        $auth = auth()->user();
        $this->authService->denyIfSuperAdmin($auth);

        $establishmentUuid = $this->establishmentAccessService->resolveEstablishmentUuid($request, auth()->user());

        if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
            auth()->user(),
            $establishmentUuid,
            'Vous n\'êtes pas autorisé à éffectuer des opérations pour cet établissement.'
        )) {
            return $accessError;
        }

        if (empty($establishmentUuid)) {
            throw ValidationException::withMessages([
                'establishment_uuid' => ["L'en-tête X-Establishment-Uuid est requis."],
            ]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'secret_key' => ['nullable', 'string', 'min:8', 'max:255'],
            'initial_balance' => ['required', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'type' => ['required', Rule::enum(CashRegisterType::class)],
            'status' => ['sometimes', Rule::enum(CashRegisterStatus::class)],
            'user_id' => ['nullable', Rule::exists('users', 'id')],
        ]);

        $plainSecretKey = $validated['secret_key'] ?? 'CR12345@2026';
        $initialBalance = round((float) $validated['initial_balance'], 2);
        $type = $validated['type'] instanceof CashRegisterType
            ? $validated['type']
            : CashRegisterType::from($validated['type']);
        $userId = $validated['user_id'] ?? null;

        $cashRegister = DB::transaction(function () use (
            $validated,
            $type,
            $userId,
            $plainSecretKey,
            $establishmentUuid,
            $auth,
            $initialBalance
        ) {
            if ($type === CashRegisterType::MAIN) {
                $existsMain = CashRegister::where('establishment_uuid', $establishmentUuid)
                    ->where('type', CashRegisterType::MAIN->value)
                    ->lockForUpdate()
                    ->exists();

                if ($existsMain) {
                    throw ValidationException::withMessages([
                        'type' => ["Une caisse principale existe déjà pour cet établissement."],
                    ]);
                }
            }

            if ($userId !== null) {
                $userAlreadyHasCashRegister = CashRegister::where('establishment_uuid', $establishmentUuid)
                    ->where('user_id', $userId)
                    ->lockForUpdate()
                    ->exists();

                if ($userAlreadyHasCashRegister) {
                    throw ValidationException::withMessages([
                        'user_id' => ["Cet utilisateur est déjà affecté à une caisse dans cet établissement."],
                    ]);
                }
            }

            return CashRegister::create([
                'establishment_uuid' => $establishmentUuid,
                'created_by' => $auth->id,
                'updated_by' => $auth->id,
                'name' => trim($validated['name']),
                'secret_key' => Hash::make($plainSecretKey),
                'initial_balance' => $initialBalance,
                'current_balance' => $initialBalance,
                'is_active' => $validated['is_active'] ?? true,
                'type' => $type->value,
                'status' => $validated['status'] ?? CashRegisterStatus::CLOSED->value,
                'user_id' => $userId,
            ]);
        });

        return response()->json([
            'message' => 'Caisse créée avec succès.',
            'data' => $cashRegister->fresh(),
            'secret_key' => $plainSecretKey,
        ], 201);
    }

    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission CashRegisterController::update
     * @permission_desc Modifier une caisse
     * @is_client true
     * @is_super_admin true
     */
    public function update(Request $request, string $uuid, LicenseService $licenseService): JsonResponse
    {
        if ($errorResponse = $licenseService->validateActiveLicense($request)) {
            return $errorResponse;
        }

        $auth = auth()->user();
        $this->authService->denyIfSuperAdmin($auth);

        $establishmentUuid = $this->establishmentAccessService->resolveEstablishmentUuid($request, auth()->user());

        if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
            auth()->user(),
            $establishmentUuid,
            'Vous n\'êtes pas autorisé à éffectuer des opérations pour cet établissement.'
        )) {
            return $accessError;
        }

        if (empty($establishmentUuid)) {
            throw ValidationException::withMessages([
                'establishment_uuid' => ["L'en-tête X-Establishment-Uuid est requis."],
            ]);
        }

        $cashRegister = CashRegister::where('uuid', $uuid)
            ->where('establishment_uuid', $establishmentUuid)
            ->firstOrFail();

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:150'],
            'secret_key' => ['nullable', 'string', 'min:8', 'max:255'],
            'initial_balance' => ['sometimes', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'type' => ['sometimes', Rule::enum(CashRegisterType::class)],
            'status' => ['sometimes', Rule::enum(CashRegisterStatus::class)],
            'user_id' => ['nullable', Rule::exists('users', 'id')],
        ]);

        $newType = null;
        if (array_key_exists('type', $validated)) {
            $newType = $validated['type'] instanceof CashRegisterType
                ? $validated['type']
                : CashRegisterType::from($validated['type']);
        }

        $hasUserId = array_key_exists('user_id', $validated);
        $newUserId = $hasUserId ? $validated['user_id'] : null;

        $updatedCashRegister = DB::transaction(function () use (
            $validated,
            $newType,
            $hasUserId,
            $newUserId,
            $cashRegister,
            $establishmentUuid,
            $auth
        ) {
            if ($newType === CashRegisterType::MAIN) {
                $existsMain = CashRegister::where('establishment_uuid', $establishmentUuid)
                    ->where('type', CashRegisterType::MAIN->value)
                    ->where('uuid', '!=', $cashRegister->uuid)
                    ->lockForUpdate()
                    ->exists();

                if ($existsMain) {
                    throw ValidationException::withMessages([
                        'type' => ["Une caisse principale existe déjà pour cet établissement."],
                    ]);
                }
            }

            if ($hasUserId && $newUserId !== null) {
                $userAlreadyHasCashRegister = CashRegister::where('establishment_uuid', $establishmentUuid)
                    ->where('user_id', $newUserId)
                    ->where('uuid', '!=', $cashRegister->uuid)
                    ->lockForUpdate()
                    ->exists();

                if ($userAlreadyHasCashRegister) {
                    throw ValidationException::withMessages([
                        'user_id' => ["Cet utilisateur est déjà affecté à une caisse dans cet établissement."],
                    ]);
                }
            }

            $payload = [
                'updated_by' => $auth->id,
            ];

            if (array_key_exists('name', $validated)) {
                $payload['name'] = trim($validated['name']);
            }

            if (!empty($validated['secret_key'])) {
                $payload['secret_key'] = Hash::make($validated['secret_key']);
            }

            if (array_key_exists('initial_balance', $validated)) {
                $newInitialBalance = round((float) $validated['initial_balance'], 2);
                $diff = round($newInitialBalance - round((float) $cashRegister->initial_balance, 2), 2);

                $payload['initial_balance'] = $newInitialBalance;
                $payload['current_balance'] = round((float) $cashRegister->current_balance + $diff, 2);
            }

            if ($newType !== null) {
                $payload['type'] = $newType->value;
            }

            if ($hasUserId) {
                $payload['user_id'] = $newUserId;
            }

            foreach (['is_active', 'status'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $payload[$field] = $validated[$field];
                }
            }

            $cashRegister->update($payload);

            return $cashRegister->fresh(['establishment', 'user', 'creator', 'updater']);
        });

        return response()->json([
            'message' => 'Caisse mise à jour avec succès.',
            'data' => $updatedCashRegister,
        ]);
    }

    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission CashRegisterController::updateStatus
     * @permission_desc Activer/Désactiver une caisse
     * @is_client true
     * @is_super_admin true
     */
    public function updateStatus(Request $request, string $uuid, LicenseService $licenseService): JsonResponse
    {
        if ($errorResponse = $licenseService->validateActiveLicense($request)) {
            return $errorResponse;
        }

        $auth = auth()->user();
        $this->authService->denyIfSuperAdmin($auth);

        $establishmentUuid = $this->establishmentAccessService->resolveEstablishmentUuid($request, auth()->user());

        if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
            auth()->user(),
            $establishmentUuid,
            'Vous n\'êtes pas autorisé à éffectuer des opérations pour cet établissement.'
        )) {
            return $accessError;
        }

        if (empty($establishmentUuid)) {
            throw ValidationException::withMessages([
                'establishment_uuid' => ["L'en-tête X-Establishment-Uuid est requis."],
            ]);
        }

        $validated = $request->validate([
            'is_active' => ['nullable', 'boolean'],
        ]);

        $cashRegister = CashRegister::where('uuid', $uuid)
            ->where('establishment_uuid', $establishmentUuid)
            ->firstOrFail();

        $isActive = array_key_exists('is_active', $validated) && $validated['is_active'] !== null
            ? (bool) $validated['is_active']
            : !$cashRegister->is_active;

        $cashRegister->update([
            'is_active' => $isActive,
            'updated_by' => $auth->id,
        ]);

        return response()->json([
            'status' => true,
            'message' => $isActive ? 'Caisse activée avec succès.' : 'Caisse désactivée avec succès.',
            'data' => $cashRegister->fresh(),
        ]);
    }

    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission CashRegisterController::show
     * @permission_desc Afficher les détails d'une caisse
     * @is_client true
     * @is_super_admin true
     */
    public function show(Request $request, string $uuid, LicenseService $licenseService): JsonResponse
    {
        if ($errorResponse = $licenseService->validateActiveLicense($request)) {
            return $errorResponse;
        }

        $auth = auth()->user();
        $this->authService->denyIfSuperAdmin($auth);

        $establishmentUuid = $this->establishmentAccessService->resolveEstablishmentUuid($request, auth()->user());

        if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
            auth()->user(),
            $establishmentUuid,
            'Vous n\'êtes pas autorisé à éffectuer des opérations pour cet établissement.'
        )) {
            return $accessError;
        }

        if (empty($establishmentUuid)) {
            throw ValidationException::withMessages([
                'establishment_uuid' => ["L'en-tête X-Establishment-Uuid est requis."],
            ]);
        }

        $cashRegister = CashRegister::with(['establishment', 'user', 'creator', 'updater'])
            ->where('uuid', $uuid)
            ->where('establishment_uuid', $establishmentUuid)
            ->firstOrFail();

        return response()->json([
            'status' => true,
            'message' => 'Détails de la caisse récupérés avec succès.',
            'data' => $cashRegister,
        ]);
    }

    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission CashRegisterController::getByUserAndEstablishment
     * @permission_desc Afficher les caisses par utilisateur
     * @is_client true
     * @is_super_admin true
     */
    public function getByUserAndEstablishment(Request $request): JsonResponse
    {

        $establishmentUuid = $request->header('X-Establishment-Uuid');
        $auth = auth()->user();

        $cashRegister = CashRegister::with([
            'establishment:uuid,name',
            'user:id,nom_utilisateur,login',
            'activeSession',
        ])
            ->where('establishment_uuid', $establishmentUuid)
            ->where('user_id', $auth->id)
            ->where('is_active', true)
            ->where('type', '!=', 'main')
            ->first();

        if (! $cashRegister) {
            return response()->json([
                'status'  => false,
                'message' => 'Aucune caisse active n\'est associée à cet utilisateur pour cet établissement.',
                'data'    => null,
            ], 200);
        }

        $session = $cashRegister->activeSession;
        $currentBalance = (float) ($session->expected_closing_balance
            ?? $session->opening_balance
            ?? $cashRegister->current_balance
            ?? 0);

        $openingBalance = (float) ($session->opening_balance ?? 0);
        $variationPercent = $openingBalance > 0
            ? round((($currentBalance - $openingBalance) / $openingBalance) * 100, 1)
            : null;

        return response()->json([
            'status' => true,
            'data'   => [
                'cash_register'     => $cashRegister,
                'active_session'    => $session,
                'is_open'           => (bool) $session,
                'current_balance'   => $currentBalance,
                'variation_percent' => $variationPercent,
                'opened_since'      => $session?->opened_at
                    ? $session->opened_at->format('H\hi')
                    : null,
            ],
        ]);
    }

    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission CashRegisterController::open
     * @permission_desc Ouvrir une caisse
     * @is_client true
     * @is_super_admin true
     */
    public function open(Request $request, string $uuid): JsonResponse
    {
        $validated = $request->validate([
            'secret_key' => ['required', 'string'],
        ]);

        $cashRegister = CashRegister::where('uuid', $uuid)->firstOrFail();

        try {
            $establishmentUuid = $this->establishmentAccessService->resolveEstablishmentUuid($request, auth()->user());

            if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
                auth()->user(),
                $establishmentUuid,
                'Vous n\'êtes pas autorisé à éffectuer des opérations pour cet établissement.'
            )) {
                return $accessError;
            }
            $data = $this->cashRegisterService->open(
                $cashRegister,
                $validated['secret_key'],
                auth()->id()
            );

            return response()->json([
                'status'  => true,
                'message' => 'Caisse ouverte et session démarrée avec succès.',
                'data'    => $data,
            ]);
        } catch (ValidationException $e) {
            return $this->transitionErrorResponse($cashRegister, $e);
        }
    }


    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission CashRegisterController::pause
     * @permission_desc Mettre la caisse en pause
     * @is_client true
     * @is_super_admin true
     */
    public function pause(Request $request, string $uuid): JsonResponse
    {
        $cashRegister = CashRegister::where('uuid', $uuid)->firstOrFail();

        try {
            $establishmentUuid = $this->establishmentAccessService->resolveEstablishmentUuid($request, auth()->user());

            if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
                auth()->user(),
                $establishmentUuid,
                'Vous n\'êtes pas autorisé à éffectuer des opérations pour cet établissement.'
            )) {
                return $accessError;
            }
            $data = $this->cashRegisterService->pause(
                $cashRegister,
                auth()->id()
            );

            return response()->json([
                'status'  => true,
                'message' => 'Caisse mise en pause avec succès.',
                'data'    => $data,
            ]);
        } catch (ValidationException $e) {
            return $this->transitionErrorResponse($cashRegister, $e);
        }
    }

    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission CashRegisterController::resume
     * @permission_desc Reouvrir la caisse en pause
     * @is_client true
     * @is_super_admin true
     */
    public function resume(Request $request, string $uuid): JsonResponse
    {
        $validated = $request->validate([
            'secret_key' => ['required', 'string'],
        ]);
        $cashRegister = CashRegister::where('uuid', $uuid)->firstOrFail();
        try {
            $establishmentUuid = $this->establishmentAccessService->resolveEstablishmentUuid($request, auth()->user());

            if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
                auth()->user(),
                $establishmentUuid,
                'Vous n\'êtes pas autorisé à éffectuer des opérations pour cet établissement.'
            )) {
                return $accessError;
            }
            $data = $this->cashRegisterService->resume(
                $cashRegister,
                $validated['secret_key'],
                auth()->id()
            );
            return response()->json([
                'status'  => true,
                'message' => 'Caisse reprise avec succès.',
                'data'    => $data,
            ]);
        } catch (ValidationException $e) {
            return $this->transitionErrorResponse($cashRegister, $e);
        }
    }

    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission CashRegisterController::close
     * @permission_desc Fermer la caisse en pause
     * @is_client true
     * @is_super_admin true
     */
    public function close(Request $request, string $uuid): JsonResponse
    {
        $validated = $request->validate([
            'secret_key' => ['required', 'string'],
        ]);

        $cashRegister = CashRegister::where('uuid', $uuid)->firstOrFail();

        try {
            $establishmentUuid = $this->establishmentAccessService->resolveEstablishmentUuid($request, auth()->user());

            if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
                auth()->user(),
                $establishmentUuid,
                'Vous n\'êtes pas autorisé à éffectuer des opérations pour cet établissement.'
            )) {
                return $accessError;
            }
            $data = $this->cashRegisterService->close(
                $cashRegister,
                $validated['secret_key'],
                auth()->id()
            );

            return response()->json([
                'status'  => true,
                'message' => 'Caisse fermée et session clôturée avec succès.',
                'data'    => $data,
            ]);
        } catch (ValidationException $e) {
            return $this->transitionErrorResponse($cashRegister, $e);
        }
    }

    /**
     * @param Request $request
     * @param CashRegister $cashRegister
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission CashRegisterController::changeSecretKey
     * @permission_desc Modifier le code secret d'une caisse
     * @is_client true
     * @is_super_admin true
     */
    public function changeSecretKey(Request $request, CashRegister $cashRegister): JsonResponse
    {
        $user = $request->user() ?? auth()->user();

        if ($user?->is_sub_user && (int) $cashRegister->user_id !== (int) $user->id) {
            return response()->json([
                'status'  => false,
                'message' => 'Vous n\'êtes pas autorisé à modifier le code secret de cette caisse.',
            ], 403);
        }

        $isDefault = $this->cashRegisterService->isDefault($cashRegister);

        $validated = $request->validate([
            'current_secret_key' => [$isDefault ? 'nullable' : 'required', 'string'],
            'secret_key'         => ['required', 'string', 'min:4', 'max:20', 'confirmed'],
        ], [
            'current_secret_key.required' => 'Veuillez saisir le code secret actuel.',
            'secret_key.required'         => 'Veuillez saisir le nouveau code secret.',
            'secret_key.min'              => 'Le nouveau code secret doit contenir au moins 4 caractères.',
            'secret_key.confirmed'        => 'La confirmation du code secret ne correspond pas.',
        ]);
        $establishmentUuid = $this->establishmentAccessService->resolveEstablishmentUuid($request, auth()->user());

        if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
            auth()->user(),
            $establishmentUuid,
            'Vous n\'êtes pas autorisé à éffectuer des opérations pour cet établissement.'
        )) {
            return $accessError;
        }

        $updatedRegister = $this->cashRegisterService->changeSecretKey(
            $cashRegister,
            $validated['secret_key'],
            $validated['current_secret_key'] ?? null,
            $user?->id
        );

        $recipients = User::whereIn(
            'id',
            UserEstablishment::where('establishment_uuid', $updatedRegister->establishment_uuid)->select('user_id')
        )->get();

        if ($recipients->isNotEmpty()) {
            $message = "Le code secret de la caisse {$updatedRegister->name} a été modifié.";
            Notification::send($recipients, new CashRegisterSecretKeyChangedNotification($message, $updatedRegister));
        }

        return response()->json([
            'status'  => true,
            'message' => 'Code secret mis à jour avec succès.',
            'data'    => $updatedRegister,
        ]);
    }
    /**
     * @param Request $request
     * @param CashRegister $cashRegister
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission CashRegisterController::resetSecretKey
     * @permission_desc Réinitialiser le code secret oublié d'une caisse
     * @is_client true
     * @is_super_admin true
     */
    public function resetSecretKey(Request $request, CashRegister $cashRegister): JsonResponse
    {
        $user = $request->user() ?? auth()->user();

        if ($user?->is_sub_user && (int) $cashRegister->user_id !== (int) $user->id) {
            return response()->json([
                'status'  => false,
                'message' => 'Vous n\'êtes pas autorisé à réinitialiser le code secret de cette caisse.',
            ], 403);
        }

        $validated = $request->validate([
            'password' => ['required', 'string'],
        ], [
            'password.required' => 'Veuillez saisir le mot de passe de votre compte pour confirmer.',
        ]);

        if (!$user || !Hash::check($validated['password'], (string) $user->password)) {
            throw ValidationException::withMessages([
                'password' => ['Le mot de passe du compte est incorrect.'],
            ]);
        }
        $establishmentUuid = $this->establishmentAccessService->resolveEstablishmentUuid($request, auth()->user());

        if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
            auth()->user(),
            $establishmentUuid,
            'Vous n\'êtes pas autorisé à éffectuer des opérations pour cet établissement.'
        )) {
            return $accessError;
        }

        $result = $this->cashRegisterService->resetSecretKey(
            $cashRegister,
            null,
            $user->id
        );

        $updatedRegister = $result['cash_register'];
        $temporarySecretKey = $result['temporary_secret_key'];

        $recipients = User::whereIn(
            'id',
            UserEstablishment::where('establishment_uuid', $updatedRegister->establishment_uuid)->select('user_id')
        )->get();

        if ($recipients->isNotEmpty()) {
            $message = "Le code secret de la caisse {$updatedRegister->name} a été réinitialisé. Nouveau code secret : {$temporarySecretKey}";
            Notification::send(
                $recipients,
                new CashRegisterSecretKeyResetNotification($message, $updatedRegister, $temporarySecretKey)
            );
        }

        return response()->json([
            'status'  => true,
            'message' => "Code secret réinitialisé. Nouveau code secret : {$temporarySecretKey}. Veuillez définir votre code personnel.",
            'data'    => [
                'cash_register'        => $updatedRegister,
                'temporary_secret_key' => $temporarySecretKey,
            ],
        ]);
    }

    private function transitionErrorResponse(CashRegister $cashRegister, ValidationException $e): JsonResponse
    {
        $firstMessage = collect($e->errors())->flatten()->first() ?? 'Opération non autorisée.';
        $currentStatus = $this->cashRegisterService->resolveStatus($cashRegister)?->value;

        return response()->json([
            'status'         => false,
            'message'        => $firstMessage,
            'current_status' => $currentStatus,
            'errors'         => $e->errors(),
        ], 422);
    }
}
