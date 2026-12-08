<?php

namespace App\Http\Controllers\Authorization;

use App\Http\Controllers\Controller;
use App\Http\Requests\Authorization\PermissionRequest;
use App\Models\Permission;
use App\Models\PermissionCategory;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * @permission_category Gestion des permissions
 * @is_super_admin true
 */
class PermissionController extends Controller
{

    public function index(Request $request): JsonResponse
    {
        $perPage = $request->get("per_page");
        $page = $request->get("page");

        $query = Permission::with([
            'roles:id,name',
            'createdBy:id,nom_utilisateur',
            'updatedBy:id,nom_utilisateur',
            'category:id,libelle',
        ]);

        if($search = trim($request->input('search'))){
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('guard_name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }
        $query->orderBy('name', 'asc');
        if ($perPage && $page) {
            $permissions = $query->paginate(perPage: $perPage, page: $page);
        } else {
            $permissions = $query->get();
        }

        return response()->json([
            'permissions' => $permissions,
        ]);
    }


    /**
     * @return JsonResponse
     *
     * @permission PermissionController::permissionsByCategory
     * @permission_desc Afficher les permissions par catégories
     */
    public function permissionsByCategory(Request $request): JsonResponse
    {
        $search = $request->input('search');
        $currentUser = auth()->user();
        $isSuperAdmin = (bool) $currentUser?->is_super_admin;

        $allowedPermissionIds = [];

        if (! $isSuperAdmin && $currentUser) {
            $establishmentUuid = $request->input('establishment_uuid')
                ?: $currentUser->establishment_uuid;

            $roleIds = $request->filled('role_id')
                ? [(int) $request->input('role_id')]
                : $currentUser->roles()->pluck('id')->all();

            $allowedPermissionIds = DB::table('role_has_permissions')
                ->where('active', 1)
                ->when($establishmentUuid, function ($q) use ($establishmentUuid) {
                    $q->where('establishment_uuid', $establishmentUuid);
                })
                ->when(! empty($roleIds), function ($q) use ($roleIds) {
                    $q->whereIn('role_id', $roleIds);
                })
                ->distinct()
                ->pluck('permission_id')
                ->all();
        }

        $categories = PermissionCategory::query()
            ->when(! $isSuperAdmin, function ($q) use ($allowedPermissionIds) {
                $q->where('is_super_admin', false)
                    ->whereHas('permissions', function ($permQ) use ($allowedPermissionIds) {
                        $permQ->whereIn('permissions.id', $allowedPermissionIds);
                    });
            })
            ->with(['permissions' => function ($query) use ($search, $isSuperAdmin, $allowedPermissionIds) {
                $query->orderBy('name', 'asc');

                if (! $isSuperAdmin) {
                    $query->whereIn('permissions.id', $allowedPermissionIds);
                }

                if ($search) {
                    $query->where(function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%")
                            ->orWhere('description', 'like', "%{$search}%");
                    });
                }
            }])
            ->when($search, function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('libelle', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%");
                });
            })
            ->orderBy('libelle', 'asc')
            ->get();

        return response()->json([
            'categories' => $categories,
        ]);
    }

    /**
     * @param PermissionRequest $request
     * @return JsonResponse
     *
     * @permission PermissionController::store
     * @permission_desc Créer une permission
     */
    public function store(PermissionRequest $request)
    {
        Permission::create($request->validated());

        return response()->json([
            'message' => __("Permission crée avec succès !")
        ]);
    }

    /**
     * @param Permission $permission
     * @return JsonResponse
     *
     * @permission PermissionController::show
     * @permission_desc Afficher les détails d'une permission
     */
    public function show(Permission $permission)
    {
        return response()->json($permission);
    }

    /**
     * @param Permission $permission
     * @param PermissionRequest $request
     * @return JsonResponse
     *
     * @permission PermissionController::update
     * @permission_desc Modifier une permission
     */
    public function update(PermissionRequest $request, Permission $permission)
    {
        $data = $permission->system ? $request->except('name') : $request->validated();

        $permission->update($data);

        return response()->json([
            'message' => __("Permission mis à jour avec succès !")
        ], Response::HTTP_ACCEPTED);
    }

    /**
     * @param Permission $permission
     * @param int $activate
     * @return JsonResponse
     *
     * @permission PermissionController::activate
     * @permission_desc Activer / Désactiver une permission
     */
    public function activate(Permission $permission, int $activate)
    {
        $permission->update([
            'active' => $activate,
        ]);

        return \response()->json([
            'message' => __("Le permission a été " . $activate ? 'activé' : 'désactivé' . " avec succès !"),
        ]);
    }

    /**
     * @param Permission $permission
     * @param Request $request
     * @return JsonResponse
     *
     * @permission PermissionController::assignPermissionToRole
     * @permission_desc Assigner une permission à un ou plusieurs roles
     */
    public function assignPermissionToRole(Permission $permission, Request $request)
    {
        $request->validate([
            'role_ids' => ['required', 'array'],
        ]);

        $permission->permissions()->syncWithPivotValues($request->input('role_ids'), [
            'created_by' => auth()->id(),
            'updated_by' => auth()->id()
        ], false);

        return \response()->json([
            'message' => __("Roles assignées avec succès !")
        ]);
    }


    public function activatePermissionToRole(Role $role, Permission $permission, int $activate)
    {
        $permission->permissions()->updateExistingPivot($role->id, [
            'active' => $activate,
            'updated_by' => auth()->id()
        ]);

        return \response()->json([
            'message' => __("Le Role a été " . $activate ? 'activé' : 'désactivé' . " avec succès pour cette permission !"),
        ]);
    }

    public function assignPermissionToUser(Permission $permission, Request $request)
    {
        $request->validate([
            'user_ids' => ['required', 'array'],
            'user_ids.*' => ['required', 'exists:users,id'],
            'permissions' => ['array'],
        ]);

        foreach (User::findMany($request->input('user_ids')) as $user) {
            $user->permissions()->detach();
            foreach ($request->input('permissions') as $permission) {
                if($permission['centres']) {
                    foreach ($permission['centres'] as $centre_id) {
                        $user->permissions()->attach($permission['id'], [
                            'created_by' => auth()->id(),
                            'updated_by' => auth()->id(),
                            'centre_id' => $centre_id,
                        ]);
                    }
                }
                else {
                    $user->permissions()->attach($permission['id'], [
                        'created_by' => auth()->id(),
                        'updated_by' => auth()->id(),
                    ]);
                }
            }
        }

        return \response()->json([
            'message' => __("Permissions ont été assignées avec succès à ces utilisateurs!")
        ]);
    }

    public function activatePermissionToUser(Permission $permission, User $user, int $activate)
    {
        $permission->permissions()->updateExistingPivot($user->id, [
            'active' => $activate,
            'updated_by' => auth()->id()
        ]);

        return \response()->json([
            'message' => __("La permission a été " . $activate ? 'activée' : 'désactivée' . " avec succès pour cet utilisateur !"),
        ]);
    }
}
