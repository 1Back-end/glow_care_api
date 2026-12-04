<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserEstablishment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EstablishmentAccessService
{
    public function resolveEstablishmentUuid(Request $request, ?User $user = null): ?string
    {
        $user ??= auth()->user();

        return $request->header('X-Establishment-Uuid')
            ?? $request->input('establishment_uuid')
            ?? $user?->establishment_uuid;
    }

    public function hasAccess(?User $user, ?string $establishmentUuid): bool
    {
        if (!$user || empty($establishmentUuid)) {
            return false;
        }

        if ((bool) $user->is_super_admin) {
            return true;
        }

        if ($user->establishment_uuid === $establishmentUuid) {
            return true;
        }

        return UserEstablishment::where('user_id', $user->id)
            ->where('establishment_uuid', $establishmentUuid)
            ->exists();
    }

    public function ensureAccessResponse(
        ?User $user,
        ?string $establishmentUuid,
        string $forbiddenMessage = 'Vous n\'êtes pas autorisé à accéder à cet établissement.',
        string $missingMessage = 'Aucun établissement spécifié (X-Establishment-Uuid manquant).'
    ): ?JsonResponse {
        if (empty($establishmentUuid)) {
            return response()->json([
                'status'  => false,
                'message' => $missingMessage,
            ], 422);
        }

        if (!$this->hasAccess($user, $establishmentUuid)) {
            return response()->json([
                'status'  => false,
                'message' => $forbiddenMessage,
            ], 403);
        }

        return null;
    }
}
