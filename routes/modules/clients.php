<?php
use Illuminate\Support\Facades\Route;
Route::apiResource("clients", \App\Http\Controllers\Api\V1\ClientController::class);
Route::patch('clients/{uuid}/is_active', [\App\Http\Controllers\Api\V1\ClientController::class, 'updateStatus']);
Route::get('export_clients', [\App\Http\Controllers\Api\V1\ClientController::class, 'export']);
Route::get('clients/print-fidelity-card/{uuid}', [\App\Http\Controllers\Api\V1\ClientController::class, 'printFidelityCard']);
Route::post('clients/{uuid}/fidelity-card/notify-whatsapp', [\App\Http\Controllers\Api\V1\ClientController::class, 'notifyFidelityCardWhatsApp']);
