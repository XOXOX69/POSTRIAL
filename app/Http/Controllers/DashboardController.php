<?php

namespace App\Http\Controllers;
//

use App\Models\AppSetting;
use App\Models\Customer;
use App\Models\PurchaseInvoice;
use App\Models\ReturnPurchaseInvoice;
use App\Models\ReturnSaleInvoice;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceProduct;
use App\Models\SubAccount;
use App\Models\SaleReturn;
use App\Models\PurchaseReturn;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class DashboardController extends Controller
{

    public function getDashboardData(Request $request): JsonResponse
    {
        try {
            // 2.1 Validate + Date range resolve
            Validator::make($request->all(), [
                'startDate' => 'nullable|date_format:Y-m-d',
                'endDate' => 'nullable|date_format:Y-m-d|after_or_equal:startDate',
            ])->validate();

            $start = $request->query('startDate')
                ? Carbon::createFromFormat('Y-m-d', $request->query('startDate'))->startOfDay()
                : now()->startOfMonth();
            $end = $request->query('endDate')
                ? Carbon::createFromFormat('Y-m-d', $request->query('endDate'))->endOfDay()
                : now()->endOfMonth();

            // 2.2 Sales/Purchase aggregates
            $salesAgg = SaleInvoice::whereBetween('date', [$start, $end])
                ->selectRaw('COALESCE(SUM(totalAmount),0) total, COALESCE(SUM(paidAmount),0) paid, COALESCE(SUM(dueAmount),0) due')
                ->first();

            $purchaseAgg = PurchaseInvoice::whereBetween('date', [$start, $end])
                ->selectRaw('COALESCE(SUM(totalAmount),0) total, COALESCE(SUM(paidAmount),0) paid, COALESCE(SUM(dueAmount),0) due')
                ->first();

            $salesReturn = ReturnSaleInvoice::whereBetween('date', [$start, $end])
                ->sum('totalAmount') ?? 0;

            $purchaseReturn = ReturnPurchaseInvoice::whereBetween('date', [$start, $end])
                ->sum('totalAmount') ?? 0;

            // 2.3 Monthly Sales vs Purchases
            $monthlySales = SaleInvoice::whereBetween('date', [$start, $end])
                ->selectRaw("DATE_FORMAT(date, '%b') month, COALESCE(SUM(totalAmount),0) sales")
                ->groupBy('month')
                ->orderByRaw("STR_TO_DATE(month, '%b')")
                ->get();

            $monthlyPurchases = PurchaseInvoice::whereBetween('date', [$start, $end])
                ->selectRaw("DATE_FORMAT(date, '%b') month, COALESCE(SUM(totalAmount),0) purchases")
                ->groupBy('month')
                ->orderByRaw("STR_TO_DATE(month, '%b')")
                ->get();

            $monthly = $monthlySales->map(function ($row) use ($monthlyPurchases) {
                $p = $monthlyPurchases->firstWhere('month', $row->month);
                return [
                    'month' => $row->month,
                    'sales' => (int) round($row->sales),
                    'purchases' => (int) round($p->purchases ?? 0),
                ];
            })->values();

            $accounts = SubAccount::withSum(
                ['credit as credit_amount' => fn($q) => $q->whereBetween('date', [$start, $end])],
                'amount'
            )
                ->withSum(
                    ['debit as debit_amount' => fn($q) => $q->whereBetween('date', [$start, $end])],
                    'amount'
                )
                ->get()
                ->map(fn($sa) => [
                    'account' => $sa->name,
                    'amount' => (int) round(abs(($sa->credit_amount ?? 0) - ($sa->debit_amount ?? 0))),
                ])
                ->filter(fn($i) => $i['amount'] > 0)
                ->sortByDesc('amount')
                ->values();

            // 2.5 Top Orders
            $topCustomers = SaleInvoice::whereBetween('date', [$start, $end])
                ->whereNotNull('customerId')
                ->selectRaw('
        customerId,
        SUM(totalAmount) as total_sales,
        SUM(totalTaxAmount) as total_tax
    ')
                ->groupBy('customerId')
                ->orderByDesc('total_sales')
                ->with([
                    'customer' => function ($q) {
                        $q->select('id', 'firstName', 'lastName', 'phone', 'email', 'username');
                    }
                ])
                ->limit(5)
                ->get()
                ->map(function ($item) {
                    $customer = $item->customer;
                    $name = trim("{$customer->firstName} {$customer->lastName}");
                    if (empty($name)) {
                        $name = $customer->phone ?? $customer->email ?? 'Unknown';
                    }

                    return [
                        'customer' => $customer->username,
                        'username' => $customer->username,
                        'total_sales' => (int) round($item->total_sales),
                        'phone' => $customer->phone,
                    ];
                });

            // 2.6 Recent Orders
            $topProducts = SaleInvoiceProduct::whereHas('saleInvoice', function ($q) use ($start, $end) {
                $q->whereBetween('date', [$start, $end]);
            })
                ->selectRaw('
        productId,
        SUM(productQuantity) as total_quantity,
        SUM(productFinalAmount) as total_sales
    ')
                ->groupBy('productId')
                ->orderByDesc('total_sales')
                ->with([
                    'product' => function ($query) {
                        $query->select('id', 'name');
                    }
                ])
                ->limit(5)
                ->get()
                ->map(function ($item) {
                    return [
                        'product' => $item->product->name ?? 'Unknown Product',
                        'quantity' => (int) $item->total_quantity,
                        'amount' => (int) round($item->total_sales),
                    ];
                });

            // 2.7 KPI Trend + Change%
            $makeTrend = function ($model, $col) use ($start, $end) {
                $rows = $model::whereBetween('date', [$start->copy()->subDays(6), $end])
                    ->selectRaw('DATE(date) d, COALESCE(SUM(' . $col . '),0) v')
                    ->groupBy('d')
                    ->orderBy('d')
                    ->pluck('v')
                    ->toArray();

                if (count($rows) < 7) {
                    $rows = array_pad($rows, 7, end($rows) ?: 0);
                }
                return array_slice($rows, -7);
            };

            $pct = function ($trend) {
                if (count($trend) < 2)
                    return 0;

                $prev = $trend[count($trend) - 2] ?? 0;
                $curr = $trend[count($trend) - 1] ?? 0;

                if ($prev == 0) {
                    return $curr > 0 ? 100 : 0;
                }
                return round((($curr - $prev) / $prev) * 100, 1);
            };

            $saleAmountTrend = array_map(fn($v) => (int) round($v), $makeTrend(SaleInvoice::class, 'totalAmount'));
            $saleDueTrend = array_map(fn($v) => (int) round($v), $makeTrend(SaleInvoice::class, 'dueAmount'));
            $purAmountTrend = array_map(fn($v) => (int) round($v), $makeTrend(PurchaseInvoice::class, 'totalAmount'));
            $purDueTrend = array_map(fn($v) => (int) round($v), $makeTrend(PurchaseInvoice::class, 'dueAmount'));

            $kpis = [
                'totalSaleAmount' => [
                    'value' => (int) round($salesAgg->total),
                    'trend' => $saleAmountTrend,
                    'change' => $pct($saleAmountTrend),
                ],
                'totalSaleDue' => [
                    'value' => (int) round($salesAgg->due),
                    'trend' => $saleDueTrend,
                    'change' => $pct($saleDueTrend),
                ],
                'totalPurchaseAmount' => [
                    'value' => (int) round($purchaseAgg->total),
                    'trend' => $purAmountTrend,
                    'change' => $pct($purAmountTrend),
                ],
                'totalPurchaseDue' => [
                    'value' => (int) round($purchaseAgg->due),
                    'trend' => $purDueTrend,
                    'change' => $pct($purDueTrend),
                ],
            ];

            // 2.8 Final Payload — All numeric values as integers
            $payload = [
                'kpis' => $kpis,
                'sales' => [
                    'totalSale' => (int) round($salesAgg->total),
                    'breakdown' => [
                        ['label' => 'Paid', 'value' => (int) round($salesAgg->paid), 'color' => '#3b82f6'],
                        ['label' => 'Due', 'value' => (int) round($salesAgg->due), 'color' => '#f59e0b'],
                        ['label' => 'Return', 'value' => $salesReturn, 'color' => '#ef4444'],
                    ],
                ],
                'purchases' => [
                    'totalPurchase' => (int) round($purchaseAgg->total),
                    'breakdown' => [
                        ['label' => 'Paid', 'value' => (int) round($purchaseAgg->paid), 'color' => '#10b981'],
                        ['label' => 'Due', 'value' => (int) round($purchaseAgg->due), 'color' => '#f59e0b'],
                        ['label' => 'Return', 'value' => $purchaseReturn, 'color' => '#ef4444'],
                    ],
                ],
                'monthly' => $monthly,
                'accounts' => $accounts,
                'topCustomers' => $topCustomers,
                'topProduct' => $topProducts,
            ];

            return response()->json($payload, 200);

        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }
    // public function getDashboardData(Request $request): JsonResponse
    // {
    //     try {
    //         $appData = AppSetting::first();
    //         if (!$appData) {
    //             return response()->json(['error' => 'App settings not found'], 404);
    //         }
    //         if (!in_array($appData->dashboardType, ['inventory', 'e-commerce', 'both'])) {
    //             return response()->json(['error' => 'Invalid dashboard type'], 400);
    //         }

    //         if ($appData->dashboardType === 'inventory') {

    //             $allSaleInvoices = SaleInvoice::when($request->query('startDate') && $request->query('endDate'), function ($query) use ($request) {
    //                 return $query->where('date', '>=', Carbon::createFromFormat('Y-m-d', $request->query('startDate')))
    //                     ->where('date', '<=', Carbon::createFromFormat('Y-m-d', $request->query('endDate')));
    //             })
    //                 ->groupBy('date')
    //                 ->orderBy('date', 'desc')
    //                 ->selectRaw('COUNT(id) as countedId, SUM(totalAmount) as totalAmount, SUM(paidAmount) as paidAmount, SUM(dueAmount) as dueAmount, SUM(profit) as profit, date')
    //                 ->get();

    //             // $totalSaleInvoice = SaleInvoice::when($request->query('startDate') && $request->query('endDate'), function ($query) use ($request) {
    //             //     return $query->where('date', '>=', Carbon::createFromFormat('Y-m-d', $request->query('startDate')))
    //             //         ->where('date', '<=', Carbon::createFromFormat('Y-m-d', $request->query('endDate')));
    //             // })
    //             //     ->groupBy('date')
    //             //     ->orderBy('date', 'desc')
    //             //     ->selectRaw('COUNT(id) as countedId, SUM(totalAmount) as totalAmount,SUM(paidAmount) as paidAmount, SUM(dueAmount) as dueAmount, SUM(profit) as profit, date')
    //             //     ->count();

    //             $totalSaleInvoice = SaleInvoice::when($request->query('startDate') && $request->query('endDate'), function ($query) use ($request) {
    //                 return $query->where('date', '>=', Carbon::createFromFormat('Y-m-d', $request->query('startDate')))
    //                     ->where('date', '<=', Carbon::createFromFormat('Y-m-d', $request->query('endDate')));
    //             })->count();

    //             $allPurchaseInvoice = PurchaseInvoice::when($request->query('startDate') && $request->query('endDate'), function ($query) use ($request) {
    //                 return $query->where('date', '>=', Carbon::createFromFormat('Y-m-d', $request->query('startDate')))
    //                     ->where('date', '<=', Carbon::createFromFormat('Y-m-d', $request->query('endDate')));
    //             })
    //                 ->groupBy('date')
    //                 ->orderBy('date', 'desc')
    //                 ->selectRaw('COUNT(id) as countedId, SUM(totalAmount) as totalAmount,SUM(dueAmount) as dueAmount, SUM(paidAmount) as paidAmount, date')
    //                 ->get();

    //             // $totalPurchaseInvoice = PurchaseInvoice::when($request->query('startDate') && $request->query('endDate'), function ($query) use ($request) {
    //             //     return $query->where('date', '>=', Carbon::createFromFormat('Y-m-d', $request->query('startDate')))
    //             //         ->where('date', '<=', Carbon::createFromFormat('Y-m-d', $request->query('endDate')));
    //             // })
    //             //     ->groupBy('date')
    //             //     ->orderBy('date', 'desc')
    //             //     ->selectRaw('COUNT(id) as countedId, SUM(totalAmount) as totalAmount,SUM(dueAmount) as dueAmount, SUM(paidAmount) as paidAmount, date')
    //             //     ->count();

    //             $totalPurchaseInvoice = PurchaseInvoice::when($request->query('startDate') && $request->query('endDate'), function ($query) use ($request) {
    //                 return $query->where('date', '>=', Carbon::createFromFormat('Y-m-d', $request->query('startDate')))
    //                     ->where('date', '<=', Carbon::createFromFormat('Y-m-d', $request->query('endDate')));
    //             });

    //             $totalPurchaseInvoice = $totalPurchaseInvoice->count();


    //             //total sale and total purchase amount is calculated by subtracting total discount from total amount (saiyed)
    //             $cartInfo = [
    //                 'totalSaleInvoice' => $totalSaleInvoice,
    //                 'totalSaleAmount' => $allSaleInvoices->sum('totalAmount'),
    //                 'totalSaleDue' => $allSaleInvoices->sum('dueAmount'),
    //                 'totalPurchaseInvoice' => $totalPurchaseInvoice,
    //                 'totalPurchaseAmount' => $allPurchaseInvoice->sum('totalAmount'),
    //                 'totalPurchaseDue' => $allPurchaseInvoice->sum('dueAmount')
    //             ];
    //             return response()->json($cartInfo, 200);

    //         } else if ($appData->dashboardType === 'both') {

    //             $allSaleInvoice = SaleInvoice::when($request->query('startDate') && $request->query('endDate'), function ($query) use ($request) {
    //                 return $query->where('date', '>=', Carbon::createFromFormat('Y-m-d', $request->query('startDate')))
    //                     ->where('date', '<=', Carbon::createFromFormat('Y-m-d', $request->query('endDate')));
    //             })
    //                 ->groupBy('date')
    //                 ->orderBy('date', 'desc')
    //                 ->selectRaw('COUNT(id) as countedId, SUM(totalAmount) as totalAmount, SUM(paidAmount) as paidAmount, SUM(dueAmount) as dueAmount, SUM(profit) as profit, date')
    //                 ->get();

    //             $allPurchaseInvoice = PurchaseInvoice::when($request->query('startDate') && $request->query('endDate'), function ($query) use ($request) {
    //                 return $query->where('date', '>=', Carbon::createFromFormat('Y-m-d', $request->query('startDate')))
    //                     ->where('date', '<=', Carbon::createFromFormat('Y-m-d', $request->query('endDate')));
    //             })
    //                 ->groupBy('date')
    //                 ->orderBy('date', 'desc')
    //                 ->selectRaw('COUNT(id) as countedId, SUM(totalAmount) as totalAmount, SUM(dueAmount) as dueAmount, SUM(paidAmount) as paidAmount, date')
    //                 ->get();

    //             // $totalPurchaseInvoice = PurchaseInvoice::when($request->query('startDate') && $request->query('endDate'), function ($query) use ($request) {
    //             //     return $query->where('date', '>=', Carbon::createFromFormat('Y-m-d', $request->query('startDate')))
    //             //         ->where('date', '<=', Carbon::createFromFormat('Y-m-d', $request->query('endDate')));
    //             // })
    //             //     ->groupBy('date')
    //             //     ->orderBy('date', 'desc')
    //             //     ->selectRaw('COUNT(id) as countedId, SUM(totalAmount) as totalAmount, SUM(dueAmount) as dueAmount, SUM(paidAmount) as paidAmount, date')
    //             //     ->count();

    //             $totalPurchaseInvoice = PurchaseInvoice::when($request->query('startDate') && $request->query('endDate'), function ($query) use ($request) {
    //                 return $query->where('date', '>=', Carbon::createFromFormat('Y-m-d', $request->query('startDate')))
    //                     ->where('date', '<=', Carbon::createFromFormat('Y-m-d', $request->query('startDate')));
    //             })->count();


    //             $totalSaleInvoice = SaleInvoice::when($request->query('startDate') && $request->query('endDate'), function ($query) use ($request) {
    //                 return $query->where('date', '>=', Carbon::createFromFormat('Y-m-d', $request->query('startDate')))
    //                     ->where('date', '<=', Carbon::createFromFormat('Y-m-d', $request->query('endDate')));
    //             })
    //                 ->groupBy('date')
    //                 ->orderBy('date', 'desc')
    //                 ->selectRaw('COUNT(id) as countedId, SUM(totalAmount) as totalAmount, SUM(paidAmount) as paidAmount, SUM(dueAmount) as dueAmount, SUM(profit) as profit, date')
    //                 ->count();


    //             $cardInfo = [
    //                 'totalPurchaseInvoice' => $totalPurchaseInvoice,
    //                 'totalPurchaseAmount' => $allPurchaseInvoice->sum('totalAmount'),
    //                 'totalPurchaseDue' => $allPurchaseInvoice->sum('dueAmount'),
    //             ];

    //             return response()->json($cardInfo, 200);
    //         } else {
    //             return response()->json(['error' => 'Invalid dashboard type'], 400);
    //         }
    //     } catch (Exception $err) {
    //         return response()->json(['error' => $err->getMessage()], 500);
    //     }
    // }
}
