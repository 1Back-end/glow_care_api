<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ExpenseStatusEnum;
use App\Enums\TransactionStatus;
use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\Transaction;
use App\Models\UserEstablishment;
use App\Notifications\ExpenseNotification;
use App\Services\EstablishmentAccessService;
use App\Services\LicenseService;
use App\Services\UserAuthorizationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\JsonResponse;
/**
 * @permission_category Gestion des dépenses
 */
class ExpenseController extends Controller
{
    protected LicenseService $licenseService;
    protected UserAuthorizationService $authService;
    protected EstablishmentAccessService $establishmentAccessService;

    public function __construct(
        LicenseService $licenseService,
        UserAuthorizationService $authService,
        EstablishmentAccessService $establishmentAccessService
    ) {
        $this->licenseService = $licenseService;
        $this->authService = $authService;
        $this->establishmentAccessService = $establishmentAccessService;
    }
    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission ExpenseController::index
     * @permission_desc Afficher la liste des dépenses
     * @is_client true
     * @is_super_admin true
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = (int) $request->input('limit', 25);
        $page = (int) $request->input('page', 1);
        $currentUser = auth()->user();
        $establishmentUuid = $request->header('X-Establishment-Uuid') ?? $request->input('establishment_uuid');

        $query = Expense::with([
            'category:uuid,code,name',
            'regulationMethod:uuid,name',
            'establishment:uuid,name',
            'user:id,nom_utilisateur,login',
            'creator:id,nom_utilisateur,login',
            'updater:id,nom_utilisateur,login',
        ])
            ->when(!$currentUser?->is_super_admin, function ($q) use ($currentUser) {
                $userEstablishmentUuids = UserEstablishment::where('user_id', $currentUser->id)
                    ->pluck('establishment_uuid');
                $q->whereIn('establishment_uuid', $userEstablishmentUuids);
            })
            ->when($establishmentUuid, function ($q) use ($establishmentUuid) {
                $q->where('establishment_uuid', $establishmentUuid);
            })
            ->when((bool) $currentUser?->is_sub_user, function ($q) use ($currentUser) {
                $q->where(function ($subQuery) use ($currentUser) {
                    $subQuery->where('created_by', $currentUser->id)
                        ->orWhere('user_id', $currentUser->id);
                });
            })
            ->when($request->filled('status'), function ($q) use ($request) {
                $q->where('status', $request->input('status'));
            })
            ->when($request->filled('expense_categories_uuid'), function ($q) use ($request) {
                $q->where('expense_categories_uuid', $request->input('expense_categories_uuid'));
            })
            ->when($request->filled('start_date'), function ($q) use ($request) {
                $q->whereDate('expense_date', '>=', $request->input('start_date'));
            })
            ->when($request->filled('end_date'), function ($q) use ($request) {
                $q->whereDate('expense_date', '<=', $request->input('end_date'));
            });

        if ($search = trim((string) $request->input('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('label', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $expenses = $query->orderByDesc('expense_date')
            ->orderByDesc('created_at')
            ->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'status'       => true,
            'data'         => $expenses->items(),
            'current_page' => $expenses->currentPage(),
            'last_page'    => $expenses->lastPage(),
            'total'        => $expenses->total(),
        ]);
    }

    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission ExpenseController::store
     * @permission_desc Créer une dépense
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

        $establishmentUuid = $this->establishmentAccessService->resolveEstablishmentUuid($request, $auth);

        if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
            $auth,
            $establishmentUuid,
            'Vous n\'êtes pas autorisé à enregistrer une dépense pour cet établissement.'
        )) {
            return $accessError;
        }

        $validated = $request->validate([
            'expense_categories_uuid' => ['nullable', 'uuid', Rule::exists('expense_categories', 'uuid')],
            'regulation_methods_uuid' => ['nullable', 'uuid', Rule::exists('regulation_methods', 'uuid')],
            'label'                   => ['required', 'string', 'max:255'],
            'description'             => ['nullable', 'string'],
            'amount'                  => ['required', 'numeric', 'min:0.01'],
            'expense_date'            => ['nullable', 'date'],
            'status' => ['nullable', 'string', Rule::enum(ExpenseStatusEnum::class)],
        ]);

        $expenseStatus = $validated['status'] ?? ExpenseStatusEnum::PENDING->value;
        $expenseDate = $validated['expense_date'] ?? now()->toDateString();

        $expense = DB::transaction(function () use ($validated, $auth, $establishmentUuid, $expenseStatus, $expenseDate) {
            $expense = Expense::create([
                'establishment_uuid'      => $establishmentUuid,
                'expense_categories_uuid' => $validated['expense_categories_uuid'] ?? null,
                'regulation_methods_uuid' => $validated['regulation_methods_uuid'] ?? null,
                'user_id'                 => $auth->id,
                'created_by'              => $auth->id,
                'label'                   => $validated['label'],
                'description'             => $validated['description'] ?? null,
                'amount'                  => $validated['amount'],
                'expense_date'            => $expenseDate,
                'status'                  => $expenseStatus,
            ]);

            Transaction::create([
                'type'                   => 'expense',
                'label'                  => $expense->label,
                'regulation_methods_uuid' => $expense->regulation_methods_uuid,
                'establishment_uuid'     => $expense->establishment_uuid,
                'user_id'                => $expense->user_id,
                'created_by'             => $auth->id,
                'updated_by'             => $auth->id,
                'amount'                 => $expense->amount,
                'transaction_date'       => $expenseDate,
                'status'                 => $expenseStatus,
                'transactionable_type'   => Expense::class,
                'transactionable_id'     => $expense->uuid,
            ]);

            return $expense;
        });

        $expense->load([
            'category:uuid,code,name',
            'regulationMethod:uuid,name',
            'establishment:uuid,name',
            'user:id,nom_utilisateur,login',
            'creator:id,nom_utilisateur,login',
            'updater:id,nom_utilisateur,login',
        ]);

        $auth->notify(new ExpenseNotification(
            "Nouvelle dépense enregistrée : {$expense->label} (" . number_format((float) $expense->amount, 0, ',', ' ') . ')',
            $expense
        ));

        return response()->json([
            'status'  => true,
            'message' => 'Dépense enregistrée avec succès.',
            'data'    => $expense,
        ], 201);
    }


    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission ExpenseController::show
     * @permission_desc Afficher le détails d'une dépense
     * @is_client true
     * @is_super_admin true
     */
    public function show(Request $request, string $uuid): JsonResponse
    {
        if ($errorResponse = $this->licenseService->validateActiveLicense($request)) {
            return $errorResponse;
        }

        $auth = auth()->user();
        $this->authService->denyIfSuperAdmin($auth);

        $expense = Expense::with([
            'category:uuid,code,name',
            'regulationMethod:uuid,name',
            'establishment:uuid,name',
            'user:id,nom_utilisateur,login',
            'creator:id,nom_utilisateur,login',
            'updater:id,nom_utilisateur,login',
        ])->where('uuid', $uuid)->first();

        if (!$expense) {
            return response()->json([
                'status'  => false,
                'message' => 'Dépense introuvable.',
            ], 404);
        }

        if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
            $auth,
            $expense->establishment_uuid,
            'Vous n\'êtes pas autorisé à consulter une dépense de cet établissement.'
        )) {
            return $accessError;
        }

        if ((bool) $auth?->is_sub_user && $expense->created_by !== $auth->id && $expense->user_id !== $auth->id) {
            return response()->json([
                'status'  => false,
                'message' => 'Vous n\'êtes pas autorisé à consulter cette dépense.',
            ], 403);
        }

        return response()->json([
            'status' => true,
            'data'   => $expense,
        ]);
    }

    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission ExpenseController::update
     * @permission_desc Modifier une dépense
     * @is_client true
     * @is_super_admin true
     */
    public function update(Request $request, string $uuid): JsonResponse
    {
        if ($errorResponse = $this->licenseService->validateActiveLicense($request)) {
            return $errorResponse;
        }

        $auth = auth()->user();
        $this->authService->denyIfSuperAdmin($auth);

        $expense = Expense::where('uuid', $uuid)->first();

        if (!$expense) {
            return response()->json([
                'status'  => false,
                'message' => 'Dépense introuvable.',
            ], 404);
        }

        if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
            $auth,
            $expense->establishment_uuid,
            'Vous n\'êtes pas autorisé à modifier une dépense de cet établissement.'
        )) {
            return $accessError;
        }

        $isSubUser = (bool) $auth?->is_sub_user;

        if ($isSubUser && $expense->created_by !== $auth->id && $expense->user_id !== $auth->id) {
            return response()->json([
                'status'  => false,
                'message' => 'Vous n\'êtes pas autorisé à modifier cette dépense.',
            ], 403);
        }

        $validated = $request->validate([
            'expense_categories_uuid' => ['sometimes', 'nullable', 'uuid', Rule::exists('expense_categories', 'uuid')],
            'regulation_methods_uuid' => ['sometimes', 'nullable', 'uuid', Rule::exists('regulation_methods', 'uuid')],
            'label'                   => ['sometimes', 'required', 'string', 'max:255'],
            'description'             => ['sometimes', 'nullable', 'string'],
            'amount'                  => ['sometimes', 'required', 'numeric', 'min:0.01'],
            'expense_date'            => ['sometimes', 'nullable', 'date'],
            'status' => ['nullable', 'string', Rule::enum(ExpenseStatusEnum::class)],
        ]);

        $expense = DB::transaction(function () use ($validated, $auth, $expense, $isSubUser) {
            $nextStatus = $isSubUser
                ? ($expense->status?->value ?? $expense->status ?? ExpenseStatusEnum::PENDING->value)
                : ($validated['status'] ?? ($expense->status?->value ?? $expense->status));

            $nextDate = array_key_exists('expense_date', $validated)
                ? ($validated['expense_date'] ?? now()->toDateString())
                : ($expense->expense_date?->toDateString() ?? now()->toDateString());

            $expense->update([
                'expense_categories_uuid' => array_key_exists('expense_categories_uuid', $validated)
                    ? $validated['expense_categories_uuid']
                    : $expense->expense_categories_uuid,
                'regulation_methods_uuid' => array_key_exists('regulation_methods_uuid', $validated)
                    ? $validated['regulation_methods_uuid']
                    : $expense->regulation_methods_uuid,
                'label'                   => $validated['label'] ?? $expense->label,
                'description'             => array_key_exists('description', $validated)
                    ? $validated['description']
                    : $expense->description,
                'amount'                  => $validated['amount'] ?? $expense->amount,
                'expense_date'            => $nextDate,
                'status'                  => $nextStatus,
                'updated_by'              => $auth->id,
            ]);

            Transaction::where('transactionable_type', Expense::class)
                ->where('transactionable_id', $expense->uuid)
                ->update([
                    'label'                   => $expense->label,
                    'regulation_methods_uuid' => $expense->regulation_methods_uuid,
                    'amount'                  => $expense->amount,
                    'transaction_date'        => $nextDate,
                    'status'                  => $nextStatus,
                    'updated_by'              => $auth->id,
                ]);

            return $expense->fresh();
        });

        $expense->load([
            'category:uuid,code,name',
            'regulationMethod:uuid,name',
            'establishment:uuid,name',
            'user:id,nom_utilisateur,login',
            'creator:id,nom_utilisateur,login',
            'updater:id,nom_utilisateur,login',
        ]);

        $auth->notify(new ExpenseNotification(
            "Dépense mise à jour : {$expense->label} (" . number_format((float) $expense->amount, 0, ',', ' ') . ')',
            $expense
        ));

        return response()->json([
            'status'  => true,
            'message' => 'Dépense mise à jour avec succès.',
            'data'    => $expense,
        ]);
    }

    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission ExpenseController::validateExpense
     * @permission_desc Approuver une dépense
     * @is_client true
     * @is_super_admin true
     */
    public function validateExpense(Request $request, string $uuid): JsonResponse
    {
        if ($errorResponse = $this->licenseService->validateActiveLicense($request)) {
            return $errorResponse;
        }

        $auth = auth()->user();
        $this->authService->denyIfSuperAdmin($auth);

        if ((bool) $auth?->is_sub_user) {
            return response()->json([
                'status'  => false,
                'message' => 'Vous n\'êtes pas autorisé à valider une dépense.',
            ], 403);
        }

        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        if (!Hash::check($validated['password'], $auth->password)) {
            return response()->json([
                'status'  => false,
                'message' => 'Mot de passe incorrect.',
            ], 422);
        }

        $expense = Expense::where('uuid', $uuid)->first();

        if (!$expense) {
            return response()->json([
                'status'  => false,
                'message' => 'Dépense introuvable.',
            ], 404);
        }

        if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
            $auth,
            $expense->establishment_uuid,
            'Vous n\'êtes pas autorisé à valider une dépense de cet établissement.'
        )) {
            return $accessError;
        }

        $currentStatus = $expense->status?->value ?? $expense->status;

        if ($currentStatus === ExpenseStatusEnum::APPROVED->value) {
            return response()->json([
                'status'  => false,
                'message' => 'Cette dépense est déjà validée.',
            ], 422);
        }

        if ($currentStatus === ExpenseStatusEnum::CANCELLED->value) {
            return response()->json([
                'status'  => false,
                'message' => 'Impossible de valider une dépense annulée.',
            ], 422);
        }

        $expense = DB::transaction(function () use ($auth, $expense) {
            $now = now();
            $approvedStatus = ExpenseStatusEnum::APPROVED->value;

            $expense->update([
                'status'       => $approvedStatus,
                'validated_at' => $now,
                'validated_by' => $auth->id,
                'updated_by'   => $auth->id,
            ]);

            Transaction::where('transactionable_type', Expense::class)
                ->where('transactionable_id', $expense->uuid)
                ->update([
                    'status'     => TransactionStatus::VALIDATED->value,
                    'updated_by' => $auth->id,
                ]);

            return $expense->fresh();
        });

        $expense->load([
            'category:uuid,code,name',
            'regulationMethod:uuid,name',
            'establishment:uuid,name',
            'user:id,nom_utilisateur,login',
            'creator:id,nom_utilisateur,login',
            'updater:id,nom_utilisateur,login',
            'validator:id,nom_utilisateur,login',
        ]);

        $notificationMessage = "Dépense validée : {$expense->label} (" . number_format((float) $expense->amount, 0, ',', ' ') . ')';

        $auth->notify(new ExpenseNotification($notificationMessage, $expense));

        if ($expense->creator && $expense->creator->id !== $auth->id) {
            $expense->creator->notify(new ExpenseNotification($notificationMessage, $expense));
        }

        if ($expense->user && !in_array($expense->user->id, [$auth->id, $expense->creator?->id], true)) {
            $expense->user->notify(new ExpenseNotification($notificationMessage, $expense));
        }

        return response()->json([
            'status'  => true,
            'message' => 'Dépense validée avec succès.',
            'data'    => $expense,
        ]);
    }


    /**
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission ExpenseController::cancelExpense
     * @permission_desc Annuler une dépense
     * @is_client true
     * @is_super_admin true
     */
    public function cancelExpense(Request $request, string $uuid): JsonResponse
    {
        if ($errorResponse = $this->licenseService->validateActiveLicense($request)) {
            return $errorResponse;
        }

        $auth = auth()->user();
        $this->authService->denyIfSuperAdmin($auth);

        $validated = $request->validate([
            'password'            => ['required', 'string'],
            'reason_of_cancelled' => ['nullable', 'string', 'max:1000'],
        ]);

        if (!Hash::check($validated['password'], $auth->password)) {
            return response()->json([
                'status'  => false,
                'message' => 'Mot de passe incorrect.',
            ], 422);
        }

        $expense = Expense::where('uuid', $uuid)->first();

        if (!$expense) {
            return response()->json([
                'status'  => false,
                'message' => 'Dépense introuvable.',
            ], 404);
        }

        if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
            $auth,
            $expense->establishment_uuid,
            'Vous n\'êtes pas autorisé à annuler une dépense de cet établissement.'
        )) {
            return $accessError;
        }

        $isSubUser = (bool) $auth?->is_sub_user;

        if ($isSubUser && $expense->created_by !== $auth->id && $expense->user_id !== $auth->id) {
            return response()->json([
                'status'  => false,
                'message' => 'Vous n\'êtes pas autorisé à annuler cette dépense.',
            ], 403);
        }

        $currentStatus = $expense->status?->value ?? $expense->status;

        if ($currentStatus === ExpenseStatusEnum::CANCELLED->value) {
            return response()->json([
                'status'  => false,
                'message' => 'Cette dépense est déjà annulée.',
            ], 422);
        }

        if ($isSubUser && $currentStatus !== ExpenseStatusEnum::PENDING->value) {
            return response()->json([
                'status'  => false,
                'message' => 'Un sous-utilisateur ne peut annuler qu\'une dépense en attente.',
            ], 403);
        }

        $expense = DB::transaction(function () use ($validated, $auth, $expense) {
            $now = now();
            $cancelledStatus = ExpenseStatusEnum::CANCELLED->value;

            $expense->update([
                'status'              => $cancelledStatus,
                'cancelled_at'        => $now,
                'cancelled_by'        => $auth->id,
                'reason_of_cancelled' => $validated['reason_of_cancelled'] ?? null,
                'updated_by'          => $auth->id,
            ]);

            Transaction::where('transactionable_type', Expense::class)
                ->where('transactionable_id', $expense->uuid)
                ->update([
                    'status'     => $cancelledStatus,
                    'updated_by' => $auth->id,
                ]);

            return $expense->fresh();
        });

        $expense->load([
            'category:uuid,code,name',
            'regulationMethod:uuid,name',
            'establishment:uuid,name',
            'user:id,nom_utilisateur,login',
            'creator:id,nom_utilisateur,login',
            'updater:id,nom_utilisateur,login',
            'validator:id,nom_utilisateur,login',
            'canceller:id,nom_utilisateur,login',
        ]);

        $notificationMessage = "Dépense annulée : {$expense->label} (" . number_format((float) $expense->amount, 0, ',', ' ') . ')';

        $auth->notify(new ExpenseNotification($notificationMessage, $expense));

        if ($expense->creator && $expense->creator->id !== $auth->id) {
            $expense->creator->notify(new ExpenseNotification($notificationMessage, $expense));
        }

        if ($expense->user && !in_array($expense->user->id, [$auth->id, $expense->creator?->id], true)) {
            $expense->user->notify(new ExpenseNotification($notificationMessage, $expense));
        }

        return response()->json([
            'status'  => true,
            'message' => 'Dépense annulée avec succès.',
            'data'    => $expense,
        ]);
    }
}
