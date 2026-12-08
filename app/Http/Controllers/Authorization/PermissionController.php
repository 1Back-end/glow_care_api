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
     * @is_client true
     * @is_super_admin true
     */
    public function permissionsByCategory(Request $request): JsonResponse
    {
        $search = $request->input('search');
        $currentUser = auth()->user();
        $isSuperAdmin = (bool) ($currentUser?->is_super_admin ?? false);
        $isClient = (bool) ($currentUser?->is_client ?? false);

        $categories = PermissionCategory::query()
            ->when(! $isSuperAdmin, function ($q) use ($isClient) {
                if ($isClient) {
                    $q->whereHas('permissions', function ($permQ) {
                        $permQ->where('permissions.is_client', true);
                    });
                } else {
                    $q->where('is_super_admin', false);
                }
            })
            ->with(['permissions' => function ($query) use ($search, $isSuperAdmin, $isClient) {
                $query->orderBy('name', 'asc');

                if ($isSuperAdmin) {
                    $query->where('permissions.is_super_admin', true);
                } elseif ($isClient) {
                    $query->where('permissions.is_client', true);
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
     * @param Permission $permission
     * @param Request $request
     * @return JsonResponse
     *
     * @permission PermissionController::assignPermissionToRole
     * @permission_desc Assigner une permission à un ou plusieurs rôle
     * @is_client true
     * @is_super_admin true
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
