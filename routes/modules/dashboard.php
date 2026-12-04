<?php
use Illuminate\Support\Facades\Route;
Route::get('/dashboard/clients-stats', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'getClientStats']);
Route::get('/dashboard/owners-count', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'getOwnersCount']);
Route::get('/dashboard/appointments-stats', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'getAppointmentStats']);
Route::get('/dashboard/invoices-stats', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'getInvoiceStats']);
Route::get('/dashboard/invoices-variation', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'getRevenueEvolution']);
Route::get('/dashboard/top-prestations', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'getTopPrestations']);
Route::get('/dashboard/average-basket-stats', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'getAverageBasketStats']);
Route::get('/dashboard/appointments-today', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'today']);
Route::get('/dashboard/recent-activities', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'RecentActivity']);
Route::get('/dashboard/getCashRegisterStats', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'getCashRegisterStats']);
Route::get('/dashboard/payments-by-regulation-method', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'getPaymentsByRegulationMethod']);
Route::get('/dashboard/transactions/period', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'byPeriod']);
Route::get('/dashboard/transactions/today-count', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'todayTransactionsCount']);
Route::get('/dashboard/cash-registers/open-today', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'openToday']);
Route::get('/dashboard/daily-expenses-stat', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'dailyExpensesStat']);
Route::get('/dashboard/daily-revenue-stat', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'dailyRevenueStat']);
Route::get('/dashboard/revenue-expenses-evolution', [\App\Http\Controllers\Api\V1\DashboardStatisticsController::class, 'revenueExpensesEvolution']);
