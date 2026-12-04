<?php
use Illuminate\Support\Facades\Route;
Route::apiResource("expenses", \App\Http\Controllers\Api\V1\ExpenseController::class);
Route::post('expenses/{uuid}/validate', [\App\Http\Controllers\Api\V1\ExpenseController::class, 'validateExpense']);
Route::post('expenses/{uuid}/cancel', [\App\Http\Controllers\Api\V1\ExpenseController::class, 'cancelExpense']);
