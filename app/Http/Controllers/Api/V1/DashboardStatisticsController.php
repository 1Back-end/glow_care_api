<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AppointmentStatus;
use App\Enums\CashRegisterStatus;
use App\Enums\ExpenseStatusEnum;
use App\Enums\StateFacture;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\CashRegister;
use App\Models\Client;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\Prestation;
use App\Models\Transaction;
use App\Services\LicenseService;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * @permission_category Gestion des statistiques
 */

class DashboardStatisticsController extends Controller
{
    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::getClientStats
     * @permission_desc Afficher les statistiques et la croissance des clients
     * @is_client true
     * @is_super_admin true
     */
    public function getClientStats(Request $request)
    {
        $establishmentUuid = $request->header('X-Establishment-Uuid');

        $totalClients = Client::where('establishment_uuid', $establishmentUuid)->count();

        $clientsLastMonth = Client::where('establishment_uuid', $establishmentUuid)
            ->where('created_at', '<', now()->startOfMonth())
            ->count();

        $growthRate = $clientsLastMonth > 0
            ? round((($totalClients - $clientsLastMonth) / $clientsLastMonth) * 100, 1)
            : 12;

        return response()->json([
            'status' => true,
            'data' => [
                'total' => $totalClients,
                'growth' => $growthRate
            ]
        ]);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::getOwnersCount
     * @permission_desc Afficher le nombre total de propriétaires actifs
     * @is_client false
     * @is_super_admin true
     */
    public function getOwnersCount(Request $request)
    {
        $totalOwners = Owner::where('is_active', true)->count();

        return response()->json([
            'status' => true,
            'data' => [
                'total' => $totalOwners
            ]
        ]);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::getAppointmentStats
     * @permission_desc Afficher le nombre total de rendez-vous actifs
     * @is_client true
     * @is_super_admin true
     */
    public function getAppointmentStats(Request $request): JsonResponse
    {
        $establishmentUuid = $request->header('X-Establishment-Uuid');

        $totalAppointments = Appointment::where('establishment_uuid', $establishmentUuid)->count();

        $pendingAppointments = Appointment::where('establishment_uuid', $establishmentUuid)
            ->where('status', AppointmentStatus::PENDING->value)
            ->count();

        $confirmedAppointments = Appointment::where('establishment_uuid', $establishmentUuid)
            ->where('status', AppointmentStatus::COMPLETED->value)
            ->count();

        $cancelledAppointments = Appointment::where('establishment_uuid', $establishmentUuid)
            ->where('status', AppointmentStatus::CANCELLED->value)
            ->count();

        $appointmentsLastMonth = Appointment::where('establishment_uuid', $establishmentUuid)
            ->where('created_at', '<', now()->startOfMonth())
            ->count();

        $growthRate = $appointmentsLastMonth > 0
            ? round((($totalAppointments - $appointmentsLastMonth) / $appointmentsLastMonth) * 100, 1)
            : ($totalAppointments > 0 ? 100 : 0);

        return response()->json([
            'status' => true,
            'data' => [
                'total'     => $totalAppointments,
                'growth'    => $growthRate,
                'pending'   => $pendingAppointments,
                'confirmed' => $confirmedAppointments,
                'cancelled' => $cancelledAppointments,
            ]
        ]);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::getInvoiceStats
     * @permission_desc Afficher le nombre total de prestations
     * @is_client true
     * @is_super_admin true
     */
    public function getInvoiceStats(Request $request)
    {
        $establishmentUuid = $request->header('X-Establishment-Uuid');

        $baseQuery = Invoice::where('establishment_uuid', $establishmentUuid);

        $totalInvoices = (clone $baseQuery)->count();

        $invoicesLastMonth = (clone $baseQuery)
            ->where('created_at', '<', now()->startOfMonth())
            ->count();

        $growthRate = $invoicesLastMonth > 0
            ? round((($totalInvoices - $invoicesLastMonth) / $invoicesLastMonth) * 100, 1)
            : 0;

        return response()->json([
            'status' => true,
            'data' => [
                'total'  => $totalInvoices,
                'growth' => $growthRate,
            ]
        ]);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::getPaymentsByRegulationMethod
     * @permission_desc Afficher les paiements par mode de règlements
     * @is_client true
     * @is_super_admin true
     */
    public function getPaymentsByRegulationMethod(Request $request)
    {
        $auth = auth()->user();

        $establishmentUuid = $request->header('X-Establishment-Uuid') ?? $auth->establishment_uuid;

        $rows = Payment::query()
            ->leftJoin('regulation_methods', 'payments.regulation_methods_uuid', '=', 'regulation_methods.uuid')
            ->where('payments.establishment_uuid', $establishmentUuid)
            ->where('payments.status', '!=', 'cancelled')
            ->selectRaw("
            COALESCE(regulation_methods.uuid, 'unknown') as method_uuid,
            COALESCE(regulation_methods.name, 'Non défini') as label,
            COALESCE(regulation_methods.code, '') as code,
            COUNT(payments.uuid) as count,
            COALESCE(SUM(payments.amount), 0) as total_amount
        ")
            ->groupBy('method_uuid', 'label', 'code')
            ->orderByDesc('total_amount')
            ->get();

        $grandTotal = (float) $rows->sum('total_amount');

        $data = $rows->map(function ($row) use ($grandTotal) {
            $amount = (float) $row->total_amount;
            return [
                'method_uuid'  => $row->method_uuid,
                'label'        => $row->label,
                'code'         => $row->code,
                'count'        => (int) $row->count,
                'total_amount' => round($amount, 2),
                'percentage'   => $grandTotal > 0 ? round(($amount / $grandTotal) * 100, 1) : 0,
            ];
        });

        return response()->json([
            'status' => true,
            'data'   => [
                'total_amount' => round($grandTotal, 2),
                'items'        => $data,
            ],
        ]);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::getCashRegisterStats
     * @permission_desc Afficher le nombre de caisses
     * @is_client true
     * @is_super_admin true
     */
    public function getCashRegisterStats(Request $request)
    {
        $establishmentUuid = $request->header('X-Establishment-Uuid');

        $baseQuery = CashRegister::where('establishment_uuid', $establishmentUuid);

        $totalCashRegisters = (clone $baseQuery)->count();

        $cashRegistersLastMonth = (clone $baseQuery)
            ->where('created_at', '<', now()->startOfMonth())
            ->count();

        $growthRate = $cashRegistersLastMonth > 0
            ? round((($totalCashRegisters - $cashRegistersLastMonth) / $cashRegistersLastMonth) * 100, 1)
            : 0;

        return response()->json([
            'status' => true,
            'data'   => [
                'total'  => $totalCashRegisters,
                'growth' => $growthRate,
            ],
        ]);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::getRevenueEvolution
     * @permission_desc Afficher l'évolution du chiffre d'affaires
     * @is_client true
     * @is_super_admin true
     */
    public function getRevenueEvolution(Request $request)
    {
        $establishmentUuid = $request->header('X-Establishment-Uuid');

        $period = $request->query('period', '30d');
        [$unit, $count] = match ($period) {
            '7d'    => ['day', 7],
            '3m'    => ['week', 13],
            '12m'   => ['month', 12],
            default => ['day', 30],
        };

        $shift = fn (CarbonInterface $d, int $n) => match ($unit) {
            'day'   => $d->copy()->addDays($n),
            'week'  => $d->copy()->addWeeks($n),
            default => $d->copy()->addMonths($n),
        };

        $keyOf = fn (CarbonInterface $d) => match ($unit) {
            'day'   => $d->format('Y-m-d'),
            'week'  => $d->copy()->startOfWeek()->format('Y-m-d'),
            default => $d->format('Y-m'),
        };

        $first = match ($unit) {
            'day'   => now()->startOfDay(),
            'week'  => now()->startOfWeek(),
            default => now()->startOfMonth(),
        };

        $start         = $shift($first, -($count - 1));
        $previousStart = $shift($start, -$count);

        $invoices = Invoice::where('establishment_uuid', $establishmentUuid)
            ->whereIn('regulated', [
                StateFacture::IN_PROGRESS->value,
                StateFacture::PAID->value,
            ])
            ->where('created_at', '>=', $previousStart)
            ->get();

        $current  = $invoices->filter(fn ($i) => $i->created_at->gte($start));
        $previous = $invoices->filter(fn ($i) => $i->created_at->lt($start));

        $byBucket = $current
            ->groupBy(fn ($i) => $keyOf($i->created_at))
            ->map(fn ($g) => $g->sum(fn ($i) => (float) $i->total_amount));

        $evolution  = [];
        $cumulative = 0;

        for ($i = 0; $i < $count; $i++) {
            $date    = $shift($start, $i);
            $key     = $keyOf($date);
            $revenue = (float) ($byBucket[$key] ?? 0);
            $cumulative += $revenue;

            $evolution[] = [
                'key'        => $key,
                'label'      => $date->copy()->locale('fr')->isoFormat($unit === 'month' ? 'MMM YYYY' : 'D MMM'),
                'revenue'    => $revenue,
                'cumulative' => $cumulative,
            ];
        }

        $previousTotal = $previous->sum(fn ($i) => (float) $i->total_amount);

        $growthRate = $previousTotal > 0
            ? round((($cumulative - $previousTotal) / $previousTotal) * 100, 1)
            : 0;

        return response()->json([
            'status' => true,
            'data' => [
                'period'    => $period,
                'total'     => $cumulative,
                'growth'    => $growthRate,
                'evolution' => $evolution,
            ]
        ]);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::getTopPrestations
     * @permission_desc Afficher les prestations les plus demandées
     * @is_client true
     * @is_super_admin true
     */
    public function getTopPrestations(Request $request)
    {
        $establishmentUuid = $request->header('X-Establishment-Uuid');

        $start = match ($request->query('period', '30d')) {
            '7d'    => now()->subDays(6)->startOfDay(),
            '3m'    => now()->subMonths(3)->startOfDay(),
            '12m'   => now()->subMonths(12)->startOfDay(),
            'all'   => null,
            default => now()->subDays(29)->startOfDay(),
        };

        $rows = InvoiceItem::query()
            ->join('invoices', 'invoices.uuid', '=', 'invoices_items.invoices_uuid')
            ->join('prestations', 'prestations.uuid', '=', 'invoices_items.prestation_uuid')
            ->where('invoices_items.establishment_uuid', $establishmentUuid)
            ->whereNull('invoices.deleted_at')
            ->whereIn('invoices.regulated', [
                StateFacture::IN_PROGRESS->value,
                StateFacture::PAID->value,
            ])
            ->when($start, fn ($q) => $q->where('invoices.created_at', '>=', $start))
            ->groupBy('prestations.uuid', 'prestations.name')
            ->selectRaw('prestations.uuid, prestations.name, SUM(invoices_items.quantity) as total')
            ->orderByDesc('total')
            ->get();

        $grandTotal = (int) $rows->sum('total');

        $percent = fn (int $value) => $grandTotal > 0
            ? round(($value / $grandTotal) * 100, 1)
            : 0;

        $items = $rows->take(4)->map(fn ($row) => [
            'uuid'    => $row->uuid,
            'name'    => $row->name,
            'total'   => (int) $row->total,
            'percent' => $percent((int) $row->total),
        ])->values();

        $othersTotal = (int) $rows->slice(4)->sum('total');

        if ($othersTotal > 0) {
            $items->push([
                'uuid'    => null,
                'name'    => 'Autres',
                'total'   => $othersTotal,
                'percent' => $percent($othersTotal),
            ]);
        }

        return response()->json([
            'status' => true,
            'data' => [
                'total' => $grandTotal,
                'items' => $items,
            ]
        ]);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::getAverageBasketStats
     * @permission_desc Afficher les statistiques du panier moyen
     * @is_client true
     * @is_super_admin true
     */
    public function getAverageBasketStats(Request $request)
    {
        $establishmentUuid = $request->header('X-Establishment-Uuid');

        $paidInvoices = Invoice::with('items')
            ->where('establishment_uuid', $establishmentUuid)
            ->whereIn('regulated', [2, 3])
            ->get();

        $totalPaidInvoices = $paidInvoices->count();
        $totalRevenue = $paidInvoices->sum('total_amount');

        $averageBasket = $totalPaidInvoices > 0
            ? round($totalRevenue / $totalPaidInvoices, 0)
            : 0;

        $startOfMonth = now()->startOfMonth();
        $invoicesLastMonth = $paidInvoices->filter(function ($invoice) use ($startOfMonth) {
            return $invoice->created_at < $startOfMonth;
        });

        $countLastMonth = $invoicesLastMonth->count();
        $revenueLastMonth = $invoicesLastMonth->sum('total_amount');

        $averageBasketLastMonth = $countLastMonth > 0
            ? ($revenueLastMonth / $countLastMonth)
            : 0;

        $growthRate = $averageBasketLastMonth > 0
            ? round((($averageBasket - $averageBasketLastMonth) / $averageBasketLastMonth) * 100, 1)
            : 0;

        return response()->json([
            'status' => true,
            'data' => [
                'average_basket' => $averageBasket,
                'growth'         => $growthRate,
            ]
        ]);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::today
     * @permission_desc Afficher les rendez-vous du jour
     * @is_client true
     * @is_super_admin true
     */
    public function today(Request $request)
    {
        $establishmentUuid = $request->header('X-Establishment-Uuid');

        try {
            $todayStart = Carbon::today()->startOfDay();
            $todayEnd = Carbon::today()->endOfDay();

            $appointments = Appointment::with(['client:uuid,full_name', 'prestation:uuid,name'])
                ->where('establishment_uuid', $establishmentUuid)
                ->whereBetween('date_rdv', [$todayStart, $todayEnd])
                ->orderBy('date_rdv', 'asc')
                ->take(10)
                ->get();

            return response()->json([
                'status'  => true,
                'message' => 'Rendez-vous du jour récupérés avec succès.',
                'data'    => $appointments,
            ], Response::HTTP_OK);

        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Erreur lors de la récupération des rendez-vous.',
                'error'   => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::RecentActivity
     * @permission_desc Afficher les activités récentes
     * @is_client true
     * @is_super_admin true
     */
    public function RecentActivity(Request $request): JsonResponse
    {
        $establishmentUuid = $request->header('X-Establishment-Uuid');
        $limit = max(1, min((int) $request->get('limit', 1), 20));
        $maxAppointments = 1;

        $clients = Client::where('establishment_uuid', $establishmentUuid)
            ->latest('created_at')
            ->take($limit)
            ->get()
            ->map(function (Client $client) {
                $createdAt = Carbon::parse($client->created_at);
                $clientName = $client->full_name ?: 'Client';

                return [
                    'uuid'       => 'client-' . $client->uuid,
                    'type'       => 'client',
                    'priority'   => 1,
                    'title'      => 'Nouveau client',
                    'subtitle'   => "Nom : {$clientName}",
                    'time_label' => $createdAt->format('H\hi'),
                    'timestamp'  => $createdAt->toIso8601String(),
                    'sort_ts'    => $createdAt->timestamp,
                    'route_uuid' => $client->uuid,
                ];
            });

        $appointments = Appointment::with(['client:uuid,full_name', 'prestation:uuid,name'])
            ->where('establishment_uuid', $establishmentUuid)
            ->latest('created_at')
            ->take($maxAppointments)
            ->get()
            ->map(function (Appointment $appointment) {
                $createdAt = Carbon::parse($appointment->created_at);
                $clientName = $appointment->client?->full_name ?: 'Client';

                return [
                    'uuid'       => 'appointment-' . $appointment->uuid,
                    'type'       => 'appointment',
                    'priority'   => 2,
                    'title'      => $appointment->title ?: 'Nouveau rendez-vous',
                    'subtitle'   => "Client : {$clientName}",
                    'time_label' => $createdAt->format('H\hi'),
                    'timestamp'  => $createdAt->toIso8601String(),
                    'sort_ts'    => $createdAt->timestamp,
                    'route_uuid' => $appointment->uuid,
                ];
            });

        $prestations = Prestation::where('establishment_uuid', $establishmentUuid)
            ->latest('created_at')
            ->take($limit)
            ->get()
            ->map(function (Prestation $prestation) {
                $createdAt = Carbon::parse($prestation->created_at);
                $prestationName = $prestation->name ?: 'Prestation';

                return [
                    'uuid'       => 'prestation-' . $prestation->uuid,
                    'type'       => 'prestation',
                    'priority'   => 3,
                    'title'      => 'Nouvelle prestation',
                    'subtitle'   => "Prestation : {$prestationName}",
                    'time_label' => $createdAt->format('H\hi'),
                    'timestamp'  => $createdAt->toIso8601String(),
                    'sort_ts'    => $createdAt->timestamp,
                    'route_uuid' => $prestation->uuid,
                ];
            });

        $invoices = Invoice::with(['client:uuid,full_name'])
            ->where('establishment_uuid', $establishmentUuid)
            ->latest('created_at')
            ->take($limit)
            ->get()
            ->map(function (Invoice $invoice) {
                $createdAt = Carbon::parse($invoice->created_at);
                $clientName = $invoice->client?->full_name ?: 'Client';
                $reference = $invoice->code ? "Réf. {$invoice->code}" : 'Nouvelle facture';

                $rawState = $invoice->state ?? $invoice->regulated ?? null;
                $stateLabel = StateFacture::safeLabel($rawState);

                $subtitle = "{$reference} — {$clientName}";
                if ($stateLabel !== '') {
                    $subtitle .= " • {$stateLabel}";
                }

                return [
                    'uuid'       => 'invoice-' . $invoice->uuid,
                    'type'       => 'invoice',
                    'priority'   => 4,
                    'title'      => 'Nouvelle facture',
                    'subtitle'   => $subtitle,
                    'time_label' => $createdAt->format('H\hi'),
                    'timestamp'  => $createdAt->toIso8601String(),
                    'sort_ts'    => $createdAt->timestamp,
                    'route_uuid' => $invoice->uuid,
                ];
            });

        $expenses = Expense::where('establishment_uuid', $establishmentUuid)
            ->latest('created_at')
            ->take($limit)
            ->get()
            ->map(function (Expense $expense) {
                $createdAt = Carbon::parse($expense->created_at);
                $expenseLabel = $expense->label ?: 'Nouvelle dépense';
                $amountFormatted = $expense->amount !== null
                    ? number_format((float) $expense->amount, 0, ',', ' ')
                    : null;

                $subtitle = $amountFormatted
                    ? "Montant : {$amountFormatted}"
                    : ($expense->description ? \Illuminate\Support\Str::limit($expense->description, 50) : 'Dépense enregistrée');

                $statusLabel = ExpenseStatusEnum::safeLabel($expense->status);
                if ($statusLabel !== '') {
                    $subtitle .= " • {$statusLabel}";
                }

                return [
                    'uuid'       => 'expense-' . $expense->uuid,
                    'type'       => 'expense',
                    'priority'   => 5,
                    'title'      => $expenseLabel,
                    'subtitle'   => $subtitle,
                    'time_label' => $createdAt->format('H\hi'),
                    'timestamp'  => $createdAt->toIso8601String(),
                    'sort_ts'    => $createdAt->timestamp,
                    'route_uuid' => $expense->uuid,
                ];
            });

        $activities = $clients
            ->concat($appointments)
            ->concat($prestations)
            ->concat($invoices)
            ->concat($expenses)
            ->sort(function ($a, $b) {
                if ($a['sort_ts'] === $b['sort_ts']) {
                    return $a['priority'] <=> $b['priority'];
                }
                return $b['sort_ts'] <=> $a['sort_ts'];
            })
            ->take($limit)
            ->map(function ($item) {
                unset($item['sort_ts'], $item['priority']);
                return $item;
            })
            ->values();

        return response()->json([
            'status' => true,
            'data'   => $activities,
        ]);
    }


    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::byPeriod
     * @permission_desc Afficher la liste des transactions
     * @is_client true
     * @is_super_admin true
     */
    public function byPeriod(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period' => ['nullable', 'string', Rule::in(['7d', '30d', '3m', '1y'])],
            'type'   => ['nullable', 'string', Rule::in(TransactionType::values())],
            'status' => ['nullable', 'string', Rule::in(TransactionStatus::values())],
        ]);

        $period = $validated['period'] ?? '30d';
        $now = Carbon::now();

        $startDate = match ($period) {
            '7d'  => $now->copy()->subDays(7),
            '30d' => $now->copy()->subDays(30),
            '3m'  => $now->copy()->subMonths(3),
            '1y'  => $now->copy()->subYear(),
        };

        $user = auth()->user();
        $establishmentUuid = $request->header('X-Establishment-Uuid') ?? $user?->establishment_uuid;

        $baseQuery = Transaction::query()
            ->visibleTo($request->user())
            ->when($establishmentUuid, fn ($q) => $q->where('establishment_uuid', $establishmentUuid))
            ->where('transaction_date', '>=', $startDate)
            ->when(!empty($validated['type']), fn ($q) => $q->where('type', $validated['type']))
            ->when(!empty($validated['status']), fn ($q) => $q->where('status', $validated['status']));

        $allMatching = (clone $baseQuery)->get(['type', 'status', 'amount']);

        $validatedIncome = (float) $allMatching
            ->filter(fn ($tx) => ($tx->type?->value ?? $tx->type) === TransactionType::INCOME->value
                && ($tx->status?->value ?? $tx->status) === TransactionStatus::VALIDATED->value)
            ->sum('amount');

        $validatedExpense = (float) $allMatching
            ->filter(fn ($tx) => ($tx->type?->value ?? $tx->type) === TransactionType::EXPENSE->value
                && ($tx->status?->value ?? $tx->status) === TransactionStatus::VALIDATED->value)
            ->sum('amount');

        $transactions = (clone $baseQuery)
            ->with([
                'regulationMethod:uuid,name',
                'establishment:uuid,name',
                'user:id,nom_utilisateur',
                'creator:id,nom_utilisateur',
                'transactionable',
            ])
            ->orderByDesc('transaction_date')
            ->limit(25)
            ->get();

        return response()->json([
            'success' => true,
            'period'  => $period,
            'from'    => $startDate->toIso8601String(),
            'to'      => $now->toIso8601String(),
            'summary' => [
                'count'             => $allMatching->count(),
                'displayed_count'   => $transactions->count(),
                'validated_income'  => $validatedIncome,
                'validated_expense' => $validatedExpense,
                'net_validated'     => $validatedIncome - $validatedExpense,
            ],
            'data'    => $transactions,
        ], 200);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::todayTransactionsCount
     * @permission_desc Afficher le nombre de transactions par jour
     * @is_client true
     * @is_super_admin true
     */
    public function todayTransactionsCount(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $targetDate = !empty($validated['date'])
            ? Carbon::createFromFormat('Y-m-d', $validated['date'])
            : Carbon::today();

        $establishmentUuid = $request->header('X-Establishment-Uuid') ?? auth()->user()?->establishment_uuid;

        $total = Transaction::query()
            ->visibleTo($request->user())
            ->when($establishmentUuid, fn ($q) => $q->where('establishment_uuid', $establishmentUuid))
            ->whereBetween('transaction_date', [
                $targetDate->copy()->startOfDay(),
                $targetDate->copy()->endOfDay(),
            ])
            ->count();

        return response()->json([
            'success' => true,
            'total'   => $total,
            'label'   => $targetDate->isToday() ? "aujourd'hui" : $targetDate->format('d/m/Y'),
        ], 200);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::openToday
     * @permission_desc Afficher la liste des caisses ouvertes du jour
     * @is_client true
     * @is_super_admin true
     */
    public function openToday(Request $request): JsonResponse
    {
        $establishmentUuid = $request->input('establishment_uuid');

        $activeStatuses = [
            CashRegisterStatus::OPEN->value,
            CashRegisterStatus::PAUSED->value,
        ];

        $registers = CashRegister::query()
            ->when($establishmentUuid, fn ($q) => $q->where('establishment_uuid', $establishmentUuid))
            ->whereHas('sessions', function ($query) use ($activeStatuses) {
                $query->whereDate('opened_at', today())
                    ->whereIn('status', $activeStatuses);
            })
            ->with([
                'user:id,nom_utilisateur',
                'sessions' => function ($query) use ($activeStatuses) {
                    $query->whereDate('opened_at', today())
                        ->whereIn('status', $activeStatuses)
                        ->latest('opened_at')
                        ->with(['user:id,nom_utilisateur', 'opener:id,nom_utilisateur']);
                },
            ])
            ->get();

        $data = $registers->map(function (CashRegister $register) {
            $session = $register->sessions->first();
            $sessionUser = $session?->user ?? $session?->opener ?? $register->user;

            $statusEnum = $session?->status instanceof CashRegisterStatus
                ? $session->status
                : (CashRegisterStatus::tryFrom((string) ($session?->status ?? $register->status?->value ?? $register->status))
                    ?? CashRegisterStatus::CLOSED);

            $balance = $session?->expected_closing_balance
                ?? $session?->opening_balance
                ?? $register->current_balance;

            return [
                'uuid' => $register->uuid,
                'code' => $register->code,
                'session_uuid' => $session?->uuid,
                'session_code' => $session?->code,
                'name' => $register->name,
                'user' => $sessionUser ? [
                    'id' => $sessionUser->id,
                    'name' => $sessionUser->nom_utilisateur,
                ] : null,
                'opened_at' => $session?->opened_at?->format('H:i:s'),
                'opened_at_full' => $session?->opened_at?->toIso8601String(),
                'balance' => $balance,
                'status' => $statusEnum->value,
                'state' => $statusEnum->label(),
            ];
        });

        return response()->json([
            'data' => $data->values(),
        ]);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::dailyExpensesStat
     * @permission_desc Afficher les statistiques des dépenses du jour et leur évolution
     * @is_client true
     * @is_super_admin true
     */
    public function dailyExpensesStat(Request $request): JsonResponse
    {
        $establishmentUuid = $request->header('X-Establishment-Uuid');
        $now = Carbon::now();
        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $now->copy()->endOfDay();
        $yesterdayStart = $now->copy()->subDay()->startOfDay();
        $yesterdayEnd = $now->copy()->subDay()->endOfDay();

        $baseQuery = Expense::query()
            ->where('establishment_uuid', $establishmentUuid)
            ->where('status', ExpenseStatusEnum::APPROVED->value);

        $todayAmount = (float) (clone $baseQuery)
            ->whereBetween('created_at', [$todayStart, $todayEnd])
            ->sum('amount');

        $yesterdayAmount = (float) (clone $baseQuery)
            ->whereBetween('created_at', [$yesterdayStart, $yesterdayEnd])
            ->sum('amount');

        if ($yesterdayAmount > 0) {
            $variationPercent = round((($todayAmount - $yesterdayAmount) / $yesterdayAmount) * 100, 1);
        } elseif ($todayAmount > 0) {
            $variationPercent = 100.0;
        } else {
            $variationPercent = 0.0;
        }

        $trend = $variationPercent > 0 ? 'up' : ($variationPercent < 0 ? 'down' : 'flat');
        $variationLabel = ($variationPercent > 0 ? '+' : '') . rtrim(rtrim(number_format($variationPercent, 1, '.', ''), '0'), '.') . '%';

        $sparkline = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = $now->copy()->subDays($i);
            $daySum = (float) (clone $baseQuery)
                ->whereBetween('created_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
                ->sum('amount');

            $sparkline[] = [
                'date'   => $day->format('Y-m-d'),
                'label'  => $day->format('d/m'),
                'amount' => $daySum,
            ];
        }

        return response()->json([
            'status' => true,
            'data'   => [
                'title'            => 'Dépenses du jour',
                'amount'           => $todayAmount,
                'formatted_amount' => number_format($todayAmount, 0, ',', ' ') . ' FCFA',
                'currency'         => 'FCFA',
                'variation_percent'=> $variationPercent,
                'variation_label'  => $variationLabel,
                'trend'            => $trend,
                'sparkline'        => $sparkline,
            ],
        ]);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::dailyRevenueStat
     * @permission_desc Afficher les statistiques des recettes du jour et leur évolution
     * @is_client true
     * @is_super_admin true
     */
    public function dailyRevenueStat(Request $request): JsonResponse
    {
        $establishmentUuid = $request->header('X-Establishment-Uuid');
        $now = Carbon::now();

        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $now->copy()->endOfDay();
        $yesterdayStart = $now->copy()->subDay()->startOfDay();
        $yesterdayEnd = $now->copy()->subDay()->endOfDay();

        $baseQuery = Payment::query()
            ->where('payments.status', '!=', 'cancelled')
            ->whereNull('payments.deleted_at')
            ->whereHas('invoice', function ($query) use ($establishmentUuid) {
                $query->where('establishment_uuid', $establishmentUuid)
                    ->where('regulated', '!=', StateFacture::CANCELLED->value)
                    ->whereNull('deleted_at');
            });

        $todayAmount = (float) (clone $baseQuery)
            ->whereBetween('payments.created_at', [$todayStart, $todayEnd])
            ->sum('payments.amount');

        $yesterdayAmount = (float) (clone $baseQuery)
            ->whereBetween('payments.created_at', [$yesterdayStart, $yesterdayEnd])
            ->sum('payments.amount');

        if ($yesterdayAmount > 0) {
            $variationPercent = round((($todayAmount - $yesterdayAmount) / $yesterdayAmount) * 100, 1);
        } elseif ($todayAmount > 0) {
            $variationPercent = 100.0;
        } else {
            $variationPercent = 0.0;
        }

        $trend = $variationPercent > 0 ? 'up' : ($variationPercent < 0 ? 'down' : 'flat');
        $variationLabel = ($variationPercent > 0 ? '+' : '')
            . rtrim(rtrim(number_format($variationPercent, 1, '.', ''), '0'), '.')
            . '%';
        $sparkline = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = $now->copy()->subDays($i);
            $daySum = (float) (clone $baseQuery)
                ->whereBetween('payments.created_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
                ->sum('payments.amount');

            $sparkline[] = [
                'date'   => $day->format('Y-m-d'),
                'label'  => $day->format('d/m'),
                'amount' => $daySum,
            ];
        }

        return response()->json([
            'status' => true,
            'data'   => [
                'title'            => 'Recettes du jour',
                'amount'           => $todayAmount,
                'formatted_amount' => number_format($todayAmount, 0, ',', ' ') . ' FCFA',
                'currency'         => 'FCFA',
                'variation_percent'=> $variationPercent,
                'variation_label'  => $variationLabel,
                'trend'            => $trend,
                'sparkline'        => $sparkline,
            ],
        ]);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     *
     * @permission DashboardStatisticsController::revenueExpensesEvolution
     * @permission_desc Afficher l'évolution des recettes et dépenses sur les 7 derniers jours
     * @is_client true
     * @is_super_admin true
     */
    public function revenueExpensesEvolution(Request $request): JsonResponse
    {
        $establishmentUuid = $request->header('X-Establishment-Uuid');
        $now = Carbon::now()->locale('fr');
        $startDate = $now->copy()->subDays(6)->startOfDay();
        $endDate = $now->copy()->endOfDay();

        $revenuesByDay = Payment::query()
            ->selectRaw('DATE(payments.created_at) as day, SUM(payments.amount) as total')
            ->where('payments.status', '!=', 'cancelled')
            ->whereNull('payments.deleted_at')
            ->whereBetween('payments.created_at', [$startDate, $endDate])
            ->whereHas('invoice', function ($query) use ($establishmentUuid) {
                $query->where('establishment_uuid', $establishmentUuid)
                    ->where('regulated', '!=', StateFacture::CANCELLED->value)
                    ->whereNull('deleted_at');
            })
            ->groupByRaw('DATE(payments.created_at)')
            ->pluck('total', 'day');

        $expensesByDay = Expense::query()
            ->selectRaw('DATE(created_at) as day, SUM(amount) as total')
            ->where('establishment_uuid', $establishmentUuid)
            ->where('status', ExpenseStatusEnum::APPROVED->value)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->groupByRaw('DATE(created_at)')
            ->pluck('total', 'day');

        $labels = [];
        $revenues = [];
        $expenses = [];
        $series = [];

        for ($i = 6; $i >= 0; $i--) {
            $day = $now->copy()->subDays($i);
            $dateKey = $day->format('Y-m-d');

            $dayRevenue = (float) ($revenuesByDay[$dateKey] ?? 0);
            $dayExpense = (float) ($expensesByDay[$dateKey] ?? 0);

            $shortDay = ucfirst(mb_substr($day->isoFormat('ddd'), 0, 3));
            $label = "{$shortDay} " . $day->format('d');

            $labels[] = $label;
            $revenues[] = $dayRevenue;
            $expenses[] = $dayExpense;

            $series[] = [
                'date'     => $dateKey,
                'label'    => $label,
                'revenues' => $dayRevenue,
                'expenses' => $dayExpense,
            ];
        }

        return response()->json([
            'status' => true,
            'data'   => [
                'title'    => 'Évolution des recettes et dépenses (7 derniers jours)',
                'currency' => 'FCFA',
                'labels'   => $labels,
                'revenues' => $revenues,
                'expenses' => $expenses,
                'series'   => $series,
            ],
        ]);
    }
}
