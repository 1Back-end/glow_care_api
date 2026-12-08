<?php

namespace App\Http\Controllers\Api\V1;

use App\Exports\ClientsExport;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Establishment;
use App\Models\User;
use App\Models\UserEstablishment;
use App\Services\EstablishmentAccessService;
use App\Services\LicenseService;
use App\Services\UserAuthorizationService;
use Cloudinary\Cloudinary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Browsershot\Browsershot;
use Spatie\Browsershot\Exceptions\CouldNotTakeBrowsershot;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\File as FileFacade;

/**
 * @permission_category Gestion des clients
 */
class ClientController extends Controller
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
     * @return JsonResponse
     *
     * @permission ClientController::index
     * @permission_desc Afficher la liste des clients
     * @is_client true
     * @is_super_admin true
     */
    public function index(Request $request)
    {
        $perPage = $request->input('limit', 25);
        $page = $request->input('page', 1);
        $currentUser = auth()->user();

        $query = Client::with(['creator:id,nom_utilisateur', 'updater:id,nom_utilisateur'])
            ->when(!$currentUser?->is_super_admin, function ($q) use ($currentUser) {
                $userEstablishmentUuids = UserEstablishment::where('user_id', $currentUser->id)
                    ->pluck('establishment_uuid');
                $q->whereIn('establishment_uuid', $userEstablishmentUuids);
            })
            ->when($request->has('is_active'), function ($query) use ($request) {
                $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
            });

        if ($search = trim($request->input('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('full_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('second_phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('address', 'like', "%{$search}%");
            });
        }

        $clients = $query->orderBy('full_name', 'asc')
            ->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'status'       => true,
            'data'         => $clients->items(),
            'current_page' => $clients->currentPage(),
            'last_page'    => $clients->lastPage(),
            'total'        => $clients->total(),
        ]);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission ClientController::store
     * @permission_desc Créer un client
     * @is_client true
     * @is_super_admin true
     */
    public function store(Request $request, LicenseService $licenseService)
    {
        $establishmentUuid = $this->establishmentAccessService->resolveEstablishmentUuid($request, auth()->user());

        if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
            auth()->user(),
            $establishmentUuid,
            'Vous n\'êtes pas autorisé à éffectuer des opérations pour cet établissement.'
        )) {
            return $accessError;
        }

        if ($errorResponse = $licenseService->validateActiveLicense($request)) {
            return $errorResponse;
        }

        $auth = auth()->user();
        $this->authService->denyIfSuperAdmin($auth);

        $validatedData = $request->validate([
            'full_name'    => 'required|string',
            'phone'        => 'required|string',
            'second_phone' => 'nullable|string',
            'is_watsapp'   => 'nullable|boolean',
            'birth_date'   => 'nullable|date',
            'email'        => 'nullable|email',
            'address'      => 'nullable|string',
            'notes'        => 'nullable|string',
            'is_active'    => 'nullable|boolean',
        ]);

        if (Client::where('establishment_uuid', $establishmentUuid)
            ->where('phone', $validatedData['phone'])
            ->exists()) {
            return response()->json([
                'status'  => false,
                'message' => 'Un client avec ce numéro de téléphone existe déjà dans cet établissement.',
            ], 422);
        }

        $cleanNewName = strtolower(trim(preg_replace('/\s+/', ' ', $validatedData['full_name'])));
        $newWords = explode(' ', $cleanNewName);
        sort($newWords);

        $existingClients = Client::where('establishment_uuid', $establishmentUuid)->get();

        foreach ($existingClients as $client) {
            $cleanExistingName = strtolower(trim(preg_replace('/\s+/', ' ', $client->full_name)));
            $existingWords = explode(' ', $cleanExistingName);
            sort($existingWords);

            if ($newWords === $existingWords) {
                return response()->json([
                    'status'  => false,
                    'message' => "Doublon potentiel détecté : un client enregistré sous le nom de $client->full_name possède les mêmes identifiants nominatifs dans cet établissement.",
                ], 422);
            }
        }

        $phone = $validatedData['phone'];
        $email = $validatedData['email'] ?? null;
        $password = \Illuminate\Support\Str::random(8);
        $login = $phone;

        $user = \App\Models\User::create([
            'login'                 => $login,
            'email'                 => $email,
            'password'              => \Illuminate\Support\Facades\Hash::make($password),
            'nom_utilisateur'       => $validatedData['full_name'],
            'created_by'            => $auth?->id,
            'updated_by'            => $auth?->id,
        ]);

        \App\Models\UserEstablishment::firstOrCreate([
            'user_id'            => $user->id,
            'establishment_uuid' => $establishmentUuid,
        ], [
            'default'            => true,
        ]);

        $validatedData['establishment_uuid'] = $establishmentUuid;
        $validatedData['user_id'] = $user?->id;
        $validatedData['created_by'] = $auth?->id;

        $client = Client::create($validatedData);

        $establishment = Establishment::where('uuid', $establishmentUuid)->first();

        if ($establishment && $establishment->user) {
            if ($establishment->user->id !== $auth->id) {
                $establishment->user->notify(new \App\Notifications\ClientActivityNotification(
                    "Nouveau client enregistré : {$client->full_name} a été ajouté par {$auth->nom_utilisateur} dans votre établissement.",
                    $client
                ));
            }
        }

        return response()->json([
            'status'  => true,
            'message' => 'Client créé avec succès',
            'data'    => $client->load('user'),
            'user'    => $user,
        ], 201);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission ClientController::show
     * @permission_desc Afficher les détails d'un client
     * @is_client true
     * @is_super_admin true
     */
    public function show(Client $client)
    {
        return response()->json([
            'status' => true,
            'data'   => $client
        ], 200);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission ClientController::update
     * @permission_desc Mettre à jour un client
     * @is_client true
     * @is_super_admin true
     */
    public function update(Request $request, LicenseService $licenseService, $uuid)
    {
        $establishmentUuid = $this->establishmentAccessService->resolveEstablishmentUuid($request, auth()->user());

        if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
            auth()->user(),
            $establishmentUuid,
            'Vous n\'êtes pas autorisé à éffectuer des opérations pour cet établissement.'
        )) {
            return $accessError;
        }

        if ($errorResponse = $licenseService->validateActiveLicense($request)) {
            return $errorResponse;
        }

        $auth = auth()->user();
        $this->authService->denyIfSuperAdmin($auth);

        $client = Client::where('establishment_uuid', $establishmentUuid)
            ->where('uuid', $uuid)
            ->firstOrFail();

        $validatedData = $request->validate([
            'full_name'    => 'required|string',
            'phone'        => 'required|string',
            'second_phone' => 'nullable|string',
            'is_watsapp'   => 'nullable|boolean',
            'birth_date'   => 'nullable|date',
            'email'        => 'nullable|email',
            'address'      => 'nullable|string',
            'notes'        => 'nullable|string',
            'is_active'    => 'nullable|boolean',
        ]);

        if (Client::where('establishment_uuid', $establishmentUuid)
            ->where('phone', $validatedData['phone'])
            ->where('uuid', '!=', $client->uuid)
            ->exists()) {
            return response()->json([
                'status'  => false,
                'message' => 'Un client avec ce numéro de téléphone existe déjà dans cet établissement.',
            ], 422);
        }

        $cleanNewName = strtolower(trim(preg_replace('/\s+/', ' ', $validatedData['full_name'])));
        $newWords = explode(' ', $cleanNewName);
        sort($newWords);

        $existingClients = Client::where('establishment_uuid', $establishmentUuid)
            ->where('uuid', '!=', $client->uuid)
            ->get();

        foreach ($existingClients as $existingClient) {
            $cleanExistingName = strtolower(trim(preg_replace('/\s+/', ' ', $existingClient->full_name)));
            $existingWords = explode(' ', $cleanExistingName);
            sort($existingWords);

            if ($newWords === $existingWords) {
                return response()->json([
                    'status'  => false,
                    'message' => "Doublon potentiel détecté : un client enregistré sous le nom de {$existingClient->full_name} possède les mêmes identifiants nominatifs dans cet établissement.",
                ], 422);
            }
        }

        $phone = $validatedData['phone'];
        $email = $validatedData['email'] ?? null;
        $login = $phone;

        if ($client->user) {
            $client->user->update([
                'login'           => $login,
                'email'           => $email,
                'nom_utilisateur' => $validatedData['full_name'],
                'updated_by'      => $auth->id,
            ]);
        } else {
            $password = \Illuminate\Support\Str::random(8);

            $user = \App\Models\User::create([
                'login'           => $login,
                'email'           => $email,
                'password'        => \Illuminate\Support\Facades\Hash::make($password),
                'nom_utilisateur' => $validatedData['full_name'],
                'created_by'      => $auth->id,
                'updated_by'      => $auth->id,
            ]);

            $validatedData['user_id'] = $user->id;

            \App\Models\UserEstablishment::firstOrCreate([
                'user_id'            => $user->id,
                'establishment_uuid' => $establishmentUuid,
            ], [
                'default'            => true,
            ]);
        }

        $validatedData['establishment_uuid'] = $establishmentUuid;
        $validatedData['updated_by'] = $auth->id;
        $client->update($validatedData);

        $establishment = Establishment::where('uuid', $establishmentUuid)->first();

        if ($establishment && $establishment->user) {
            if ($establishment->user->id !== $auth->id) {
                $establishment->user->notify(new \App\Notifications\ClientActivityNotification(
                    "Mise à jour client : Les informations de {$client->full_name} ont été modifiées par {$auth->nom_utilisateur} dans votre établissement.",
                    $client
                ));
            }
        }

        return response()->json([
            'status'  => true,
            'message' => 'Client mis à jour avec succès',
            'data'    => $client->load('user')
        ], 200);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission ClientController::updateStatus
     * @permission_desc Activer/Désactiver un client
     * @is_client true
     * @is_super_admin true
     */
    public function updateStatus(Request $request, string $uuid,LicenseService $licenseService)
    {
        if ($errorResponse = $licenseService->validateActiveLicense($request)) {
            return $errorResponse;
        }
        $establishmentUuid = $this->establishmentAccessService->resolveEstablishmentUuid($request, auth()->user());

        if ($accessError = $this->establishmentAccessService->ensureAccessResponse(
            auth()->user(),
            $establishmentUuid,
            'Vous n\'êtes pas autorisé à éffectuer des opérations pour cet établissement.'
        )) {
            return $accessError;
        }
        $this->authService->denyIfSuperAdmin(auth()->user());
        $request->validate([
            'is_active' => 'required|boolean',
        ]);

        $client = Client::where('uuid', $uuid)->firstOrFail();

        $client->is_active = $request->is_active;
        $client->updated_by = auth()->user();
        $client->save();

        return response()->json([
            'status'  => true,
            'message' => 'Statut du client mis à jour avec succès',
            'data'    => $client
        ], 200);
    }
    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission ClientController::export
     * @permission_desc Exporter la liste des clients en Excel
     * @is_client true
     * @is_super_admin true
     */
    public function export(Request $request,LicenseService $licenseService)
    {
        if ($errorResponse = $licenseService->validateActiveLicense($request)) {
            return $errorResponse;
        }
        $auth = auth()->user();
        $this->authService->denyIfSuperAdmin($auth);
        $establishmentUuid = $request->header('X-Establishment-Uuid');

        if (empty($establishmentUuid)) {
            return response()->json([
                'status'  => false,
                'message' => 'L’en-tête X-Establishment-Uuid est manquant.',
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $fileName = mb_strtoupper('LISTE-DES-CLIENTS_') . Carbon::now()->format('Y-m-d_H-i-s') . '.xlsx';

            Excel::store(new ClientsExport($establishmentUuid), $fileName, 'exportclients');

            return response()->json([
                "success" => true,
                "message" => "Exportation des données effectuée avec succès",
                "filename" => $fileName,
                "url" => Storage::disk('exportclients')->url($fileName)
            ]);
        } catch (\Exception $e) {
            return response()->json([
                "success" => false,
                "message" => "Une erreur est survenue lors de l'exportation des données.",
                "error" => $e->getMessage()
            ], 500);
        }
    }

    /**
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission ClientController::printFidelityCard
     * @permission_desc Imprimer une carte de fidélité pour un client
     * @is_client true
     * @is_super_admin true
     */
    public function printFidelityCard(string $uuid, Request $request)
    {
        $client = Client::where('uuid', $uuid)->firstOrFail();
        $disk = config('filesystems.default', 'public');

        $oldFidelityCard = $client->fidelityCard()->latest()->first();
        if ($oldFidelityCard && $oldFidelityCard->path) {
            try {
                $oldDisk = $oldFidelityCard->disk ?: $disk;
                Storage::disk($oldDisk)->delete($oldFidelityCard->path);
            } catch (Throwable $e) {
                Log::warning('Impossible de supprimer l\'ancienne carte sur le disque : ' . $e->getMessage());
            }
            $oldFidelityCard->delete();
        }

        $establishment = $client->establishment;
        $media = $establishment?->medias()->where('name', 'logo')->first();
        $validityDays = (int) $request->input('validity', 30);

        $data = [
            'validity' => $validityDays,
            'client' => $client,
            'establishment' => $establishment,
            'logo' => ($media && file_exists(storage_path('app/public/' . $media->path . '/' . $media->filename)))
                ? base64_encode(file_get_contents(storage_path('app/public/' . $media->path . '/' . $media->filename)))
                : ($establishment?->public_logo ? @base64_encode(@file_get_contents(public_path($establishment->public_logo))) : ''),
            'mimetype' => $media ? $media->mimetype : 'image/png',
        ];

        $identifier = Str::slug($client->code ?? $client->uuid) ?: $client->uuid;
        $tempFolder = 'storage/fidelity-card';
        $fileName = time() . '_fidelity_card_' . $identifier . '.png';
        $tempRelativePath = $tempFolder . '/' . $fileName;
        $localFilePath = public_path($tempRelativePath);

        try {
            FileFacade::ensureDirectoryExists(dirname($localFilePath));

            $html = view('pdfs.fidelity-cart', $data)->render();

            $browsershot = Browsershot::html($html)
                ->noSandbox()
                ->windowSize(600, 420)
                ->deviceScaleFactor(2)
                ->showBackground();

            if (env('BROWSERSHOT_CHROME_PATH')) {
                $browsershot->setChromePath(env('BROWSERSHOT_CHROME_PATH'));
            }
            if (env('BROWSERSHOT_NODE_PATH')) {
                $browsershot->setNodeBinary(env('BROWSERSHOT_NODE_PATH'));
            }
            if (env('BROWSERSHOT_NPM_PATH')) {
                $browsershot->setNpmBinary(env('BROWSERSHOT_NPM_PATH'));
            }

            $browsershot->save($localFilePath);
        } catch (CouldNotTakeBrowsershot | Throwable $e) {
            Log::error('Erreur génération PNG carte fidélité : ' . $e->getMessage());

            return response()->json([
                'message' => __("Une erreur inattendue est survenue."),
            ], 400);
        }

        $stream = null;

        try {
            if (! FileFacade::exists($localFilePath)) {
                throw new \RuntimeException('Fichier PNG temporaire introuvable : ' . $localFilePath);
            }

            $storagePath = 'fidelity-cards/' . $fileName;
            $stream = fopen($localFilePath, 'rb');

            if ($stream === false) {
                throw new \RuntimeException('Impossible d\'ouvrir le flux PNG : ' . $localFilePath);
            }

            $stored = Storage::disk($disk)->put($storagePath, $stream);

            if (is_resource($stream)) {
                fclose($stream);
                $stream = null;
            }

            if (! $stored) {
                throw new \RuntimeException('Échec de put sur le disque ' . $disk);
            }

            $uploaded = $storagePath;
            $fileUrl = Storage::disk($disk)->url($uploaded);
        } catch (Throwable $e) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            Log::error('Erreur upload carte fidélité sur disque ' . $disk . ' : ' . $e->getMessage());
            if (FileFacade::exists($localFilePath)) {
                FileFacade::delete($localFilePath);
            }

            return response()->json([
                'message' => __("Erreur lors de l'envoi de la carte sur le stockage."),
            ], 400);
        }

        if (FileFacade::exists($localFilePath)) {
            FileFacade::delete($localFilePath);
        }

        $fidelityCard = $client->fidelityCard()->create([
            'name' => 'fidelityCard',
            'disk' => $disk,
            'path' => $uploaded,
            'filename' => $fileName,
            'mimetype' => 'image/png',
            'extension' => 'png',
            'validity' => $validityDays,
            'created_by' => auth()->id(),
        ]);

        return response()->json([
            'url' => $fileUrl,
            'card' => $fidelityCard,
        ]);
    }

    /**
     * @return \Illuminate\Http\JsonResponse
     *
     * @permission ClientController::notifyFidelityCardWhatsApp
     * @permission_desc Notifier un client sur WhatsApp pour sa carte de fidélité
     * @is_client true
     * @is_super_admin true
     */
    public function notifyFidelityCardWhatsApp(string $uuid, Request $request)
    {
        $client = Client::where('uuid', $uuid)->firstOrFail();
        $fidelityCard = $client->fidelityCard()->latest()->first();

        $cardDisk = $fidelityCard?->disk ?: config('filesystems.default', 'public');
        $fileExistsOnDisk = false;

        if ($fidelityCard && $fidelityCard->path) {
            try {
                $fileExistsOnDisk = Storage::disk($cardDisk)->exists($fidelityCard->path);
            } catch (Throwable $e) {
                Log::warning('Vérification existence carte fidélité impossible sur le disque ' . $cardDisk . ' : ' . $e->getMessage());
                $fileExistsOnDisk = false;
            }
        }

        if (! $fidelityCard || ! $fidelityCard->path || $fidelityCard->extension !== 'png' || ! $fileExistsOnDisk) {
            $genResponse = $this->printFidelityCard($uuid, $request);
            if ($genResponse->getStatusCode() >= 400) {
                return $genResponse;
            }

            $fidelityCard = $client->fidelityCard()->latest()->first();
            $cardDisk = $fidelityCard?->disk ?: config('filesystems.default', 'public');
        }

        $viewUrl = ($fidelityCard && $fidelityCard->path)
            ? Storage::disk($cardDisk)->url($fidelityCard->path)
            : null;

        $downloadUrl = $viewUrl
            ? $this->buildFidelityCardDownloadUrl(
                viewUrl: $viewUrl,
                fileName: $fidelityCard?->filename ?: 'carte-fidelite.png'
            )
            : null;

        $validityDays = (int) ($fidelityCard?->validity ?: $request->input('validity', 30));

        $establishment = $client->establishment;
        $rawPhone = $client->phone ?: $client->second_phone;
        $digits = preg_replace('/\D+/', '', (string) $rawPhone);

        if (strlen($digits) === 9 && preg_match('/^[26]/', $digits)) {
            $digits = '237' . $digits;
        }

        $clientName = trim((string) ($client->full_name ?: 'Client'));
        $countPrestations = (int) ($client->count_prestations ?? 0);

        $establishmentName = $establishment?->name ?: 'Elysium Velvet Spa et beauté';
        $establishmentPhone = $establishment?->phone ?: '659 95 24 02 / 671371914';
        $establishmentAddress = $establishment?->address ?: 'Yaoundé (Carrefour Mbankolo, face station tradex immeuble jaune (Rez de chaussée))';

        $waMessage = "Bonsoir {$clientName}, merci d’être passé dans notre institut. "
            . "Nous sommes heureux de vous annoncer qu’après 10 prestations, vous bénéficiez d’une reduction sur vos prestations "
            . "et au bout de 20 prestations, une prestation gratuite.\n\n"
            . "Prestations validées : *{$countPrestations}*\n"
            . ($downloadUrl ? "Télécharger votre carte fidélité (valable *{$validityDays} jours*) : {$downloadUrl}\n\n" : '')
            . "À très bientôt,\n"
            . "{$establishmentName}\n"
            . "Tel: {$establishmentPhone}\n"
            . "{$establishmentAddress}";

        $waLink = $digits !== ''
            ? 'https://wa.me/' . $digits . '?text=' . rawurlencode($waMessage)
            : null;

        return response()->json([
            'url' => $viewUrl,
            'download_url' => $downloadUrl,
            'whatsapp_url' => $waLink,
            'whatsapp_sent' => (bool) $waLink,
            'is_watsapp' => (bool) $client->is_watsapp,
            'card' => $fidelityCard,
        ]);
    }

    private function buildFidelityCardDownloadUrl(?string $viewUrl, string $fileName): ?string
    {
        if (! $viewUrl) {
            return null;
        }

        if (str_contains($viewUrl, 'res.cloudinary.com') && str_contains($viewUrl, '/upload/')) {
            $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName) ?: 'carte-fidelite.png';

            return preg_replace(
                '#/upload/#',
                '/upload/fl_attachment:' . $safeName . '/',
                $viewUrl,
                1
            );
        }

        return $viewUrl;
    }

}
