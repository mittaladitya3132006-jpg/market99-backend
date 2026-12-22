<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Carbon\Carbon;
use App\Services\SaleBillPayloadService;
use App\Services\ApiConfigService;

class BillComparisonController extends Controller
{
    /**
     * api_configs se config fetch karta hai by api_code
     */
    private function getApiConfig(string $apiCode): ?object
    {
        return DB::table('api_configs')
            ->where('api_code', $apiCode)
            ->where('is_active', 1)
            ->first();
    }

    /**
     * Generic HTTP GET helper — api_config ke basis pe authenticated request
     */
    private function fetchFromServer(object $config, array $queryParams = [], ?string $pathOverride = null): array
    {
        $path = $pathOverride ?? $config->endpoint_path;
        $url  = rtrim($config->base_url, '/') . '/' . ltrim($path, '/');

        $headers = json_decode($config->default_headers ?? '{}', true) ?? [];

        if ($config->auth_type === 'API_KEY_HEADER' && $config->api_key_name && $config->api_key_value) {
            $headers[$config->api_key_name] = $config->api_key_value;
        } elseif ($config->auth_type === 'ACCESS_KEY' && $config->access_key) {
            $headers['X-Access-Key'] = $config->access_key;
        } elseif ($config->auth_type === 'BASIC' && $config->username && $config->password) {
            $headers['Authorization'] = 'Basic ' . base64_encode("{$config->username}:{$config->password}");
        }

        $timeout = (int) ($config->timeout_seconds ?? 30);

        $response = Http::withHeaders($headers)
            ->withOptions(['verify' => false])  // SSL skip — internal server calls
            ->timeout($timeout)
            ->get($url, $queryParams);

        if (!$response->successful()) {
            throw new \RuntimeException(
                "API call failed [{$config->api_code}]: HTTP {$response->status()} — {$response->body()}"
            );
        }

        $json = $response->json();

        if (!isset($json['success']) || $json['success'] !== true) {
            throw new \RuntimeException(
                "API returned error [{$config->api_code}]: " . ($json['message'] ?? 'Unknown error')
            );
        }

        return $json['data'] ?? [];
    }

    /**
     * FY code derive karta hai date se (Indian FY: Apr–Mar)
     */
    private function getFyCode(?string $date = null): string
    {
        $dt   = $date ? Carbon::parse($date) : Carbon::now();
        $year = $dt->month >= 4 ? $dt->year : $dt->year - 1;
        return $year . ($year + 1);
    }

    // =========================================================================
    // GET /api/pos/bill-comparison
    // Dono servers pe same endpoint — apni DB se serve karega
    // =========================================================================
    public function index(Request $request)
    {
        try {
            $request->validate([
                'from'        => 'required|date',
                'to'          => 'required|date',
                'branch_code' => 'nullable|string',
                'fy_code'     => 'nullable|string',
            ]);

            $from       = Carbon::parse($request->input('from'))->startOfDay()->format('Y-m-d H:i:s');
            $to         = Carbon::parse($request->input('to'))->endOfDay()->format('Y-m-d H:i:s');
            $branchCode = $request->input('branch_code');
            $fyCode     = $request->input('fy_code') ?? $this->getFyCode($request->input('from'));

            $headTable = "sl_head{$fyCode}";

            if (!DB::getSchemaBuilder()->hasTable($headTable)) {
                return response()->json([
                    'success' => false,
                    'message' => "FY table missing: {$headTable}",
                ], 500);
            }

            $query = DB::table($headTable)
                ->select(
                    'invoice_no',
                    'branch_code',
                    'terminal_code',
                    'total_amount',
                    'total_qty',
                    'total_discount',
                    'total_tax',
                    'synced',
                    'sync_status',
                    'erp_invoice_no',
                    'sync_error',
                    'doc_type',
                    'pos_bill_saved_at',
                    'created_at'
                )
                ->whereBetween('pos_bill_saved_at', [$from, $to])
                ->orderBy('pos_bill_saved_at', 'asc');

            if ($branchCode) {
                $query->where('branch_code', $branchCode);
            }

            $bills = $query->get()->toArray();

            return response()->json([
                'success' => true,
                'count'   => count($bills),
                'data'    => $bills,
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'SERVER_ERROR',
                'message'    => $e->getMessage(),
            ], 500);
        }
    }

    // =========================================================================
    // GET /api/pos/bill-comparison/compare
    // Central server pe — dono servers se fetch karke compare karega
    // =========================================================================
    public function compare(Request $request)
    {
        try {
            $request->validate([
                'from'        => 'required|date',
                'to'          => 'required|date',
                'branch_code' => 'nullable|string',
                'fy_code'     => 'nullable|string',
            ]);

            $fyCode = $request->input('fy_code') ?? $this->getFyCode($request->input('from'));

            $params = array_filter([
                'from'        => $request->input('from'),
                'to'          => $request->input('to'),
                'fy_code'     => $fyCode,
                'branch_code' => $request->input('branch_code'),
            ]);

            // ── POS server se HTTP fetch ──────────────────────────────────────
            $posConfig = $this->getApiConfig('POS_BILL_LIST');
            if (!$posConfig) {
                return response()->json([
                    'success' => false,
                    'message' => 'POS_BILL_LIST config api_configs mein nahi mila',
                ], 500);
            }

            $posError = null;
            $posBills = [];

            try {
                $posBills = $this->fetchFromServer($posConfig, $params);
            } catch (\Throwable $e) {
                $posError = $e->getMessage();
            }

            // ── Central server — seedha apni DB se fetch (no HTTP call) ──────
            $centralError = null;
            $centralBills = [];

            try {
                $centralBills = $this->fetchCentralBills($request->input('from'), $request->input('to'), $fyCode, $params['branch_code'] ?? null);
            } catch (\Throwable $e) {
                $centralError = $e->getMessage();
            }

            // ── Compare ───────────────────────────────────────────────────────
            $posMap     = collect($posBills)->keyBy('invoice_no');
            $centralMap = collect($centralBills)->keyBy('invoice_no');

            $allInvoiceNos = $posMap->keys()->merge($centralMap->keys())->unique();

            $comparison = [];

            foreach ($allInvoiceNos as $invoiceNo) {
                $posRow     = $posMap->get($invoiceNo);
                $centralRow = $centralMap->get($invoiceNo);

                $onPos     = !is_null($posRow);
                $onCentral = !is_null($centralRow);

                if ($onPos && $onCentral) {
                    $status = 'synced';
                } elseif ($onPos && !$onCentral) {
                    $status = 'pending';
                } else {
                    $status = 'central_only';
                }

                $comparison[] = [
                    'invoice_no'        => $invoiceNo,
                    'branch_code'       => $posRow['branch_code']        ?? $centralRow['branch_code']        ?? null,
                    'terminal_code'     => $posRow['terminal_code']      ?? $centralRow['terminal_code']      ?? null,
                    'total_amount'      => $posRow['total_amount']       ?? $centralRow['total_amount']       ?? 0,
                    'total_qty'         => $posRow['total_qty']          ?? $centralRow['total_qty']          ?? 0,
                    'total_discount'    => $posRow['total_discount']     ?? $centralRow['total_discount']     ?? 0,
                    'total_tax'         => $posRow['total_tax']          ?? $centralRow['total_tax']          ?? 0,
                    'doc_type'          => $posRow['doc_type']           ?? $centralRow['doc_type']           ?? null,
                    'pos_bill_saved_at' => $posRow['pos_bill_saved_at']  ?? $centralRow['pos_bill_saved_at']  ?? null,
                    'erp_invoice_no'    => $centralRow['erp_invoice_no'] ?? null,
                    'sync_error'        => $centralRow['sync_error']    ?? null,
                    'status'            => $status,
                    'on_pos'            => $onPos,
                    'on_central'        => $onCentral,
                ];
            }

            $total       = count($comparison);
            $synced      = collect($comparison)->where('status', 'synced')->count();
            $pending     = collect($comparison)->where('status', 'pending')->count();
            $centralOnly = collect($comparison)->where('status', 'central_only')->count();

            return response()->json([
                'success' => true,
                'summary' => [
                    'total'        => $total,
                    'synced'       => $synced,
                    'pending_sync' => $pending,
                    'central_only' => $centralOnly,
                    'sync_percent' => $total > 0 ? round(($synced / $total) * 100, 1) : 0,
                ],
                'errors' => array_filter([
                    'pos_server'     => $posError,
                    'central_server' => $centralError,
                ]),
                'data' => collect($comparison)
                    ->sortBy('pos_bill_saved_at')
                    ->values()
                    ->toArray(),
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'SERVER_ERROR',
                'message'    => $e->getMessage(),
            ], 500);
        }
    }

    // =========================================================================
    // GET /api/pos/bill-comparison/store-date-summary
    // Central server pe — branch + date wise POS / Central / ERP count
    // =========================================================================
    public function storeDateSummary(Request $request)
    {
        try {
            $request->validate([
                'from'        => 'required|date',
                'to'          => 'required|date',
                'branch_code' => 'nullable|string',
                'fy_code'     => 'nullable|string',
            ]);

            $fyCode     = $request->input('fy_code') ?? $this->getFyCode($request->input('from'));
            $branchCode = $request->input('branch_code');

            // POS server se raw bills
                $posError = null;
                $posBills = [];
                $posConfig = $this->getApiConfig('POS_BILL_LIST');

                if ($posConfig) {
                    try {
                        $posBills = $this->fetchFromServer($posConfig, array_filter([
                            'from'        => $request->input('from'),
                            'to'          => $request->input('to'),
                            'fy_code'     => $fyCode,
                            'branch_code' => $branchCode,
                        ]));
                    } catch (\Throwable $e) {
                        $posError = $e->getMessage();
                    }
                }

                // Central server — apni DB
                $centralError = null;
                $centralBills = [];

                try {
                    $centralBills = $this->fetchCentralBills($request->input('from'), $request->input('to'), $fyCode, $branchCode);
                } catch (\Throwable $e) {
                    $centralError = $e->getMessage();
                }

                // branch_name lookup (optional — skip silently if table absent)
                $branchNames = DB::getSchemaBuilder()->hasTable('branches')
                    ? DB::table('branches')->pluck('branch_name', 'branch_code')
                    : collect();

                // Group POS bills by branch_code + date
                $posGrouped = collect($posBills)->groupBy(function ($row) {
                    return ($row['branch_code'] ?? 'UNKNOWN') . '|' . Carbon::parse($row['pos_bill_saved_at'])->format('Y-m-d');
                })->map->count();

                // Group central bills by branch_code + date, and by sync_status = 1 (ERP synced)
                $centralCollection = collect($centralBills);

                $centralGrouped = $centralCollection->groupBy(function ($row) {
                    return ($row['branch_code'] ?? 'UNKNOWN') . '|' . Carbon::parse($row['pos_bill_saved_at'])->format('Y-m-d');
                })->map->count();

                $erpGrouped = $centralCollection
                    ->filter(fn($row) => (int) ($row['sync_status'] ?? 0) === 1)
                    ->groupBy(function ($row) {
                        return ($row['branch_code'] ?? 'UNKNOWN') . '|' . Carbon::parse($row['pos_bill_saved_at'])->format('Y-m-d');
                    })->map->count();

                $desktopGrouped = $centralCollection
                    ->filter(fn($row) => strcasecmp(trim($row['mod'] ?? ''), 'Offline') === 0)
                    ->groupBy(function ($row) {
                        return ($row['branch_code'] ?? 'UNKNOWN') . '|' . Carbon::parse($row['pos_bill_saved_at'])->format('Y-m-d');
                    })->map->count();
                // ── NAYA: branch+date wise amount sum — Central ko authoritative maano,
                // agar wahan invoice na mile (still pending sync) to POS ka amount use karo,
                // taaki total value kabhi bhi zero na dikhe jab tak central pe nahi aaya.
                $posByInvoice     = collect($posBills)->keyBy('invoice_no');
                $centralByInvoice = $centralCollection->keyBy('invoice_no');
                $allInvoiceNos    = $posByInvoice->keys()->merge($centralByInvoice->keys())->unique();

                $amountGrouped = collect();
                foreach ($allInvoiceNos as $invoiceNo) {
                    $row = $centralByInvoice->get($invoiceNo) ?? $posByInvoice->get($invoiceNo);
                    if (!$row) continue;

                    $key = ($row['branch_code'] ?? 'UNKNOWN') . '|' . Carbon::parse($row['pos_bill_saved_at'])->format('Y-m-d');
                    $amountGrouped->put($key, $amountGrouped->get($key, 0) + (float) ($row['total_amount'] ?? 0));
                }

                $allKeys = $posGrouped->keys()
                    ->merge($centralGrouped->keys())
                    ->unique();

                $summary = $allKeys->map(function ($key) use ($posGrouped, $centralGrouped, $erpGrouped, $amountGrouped, $branchNames, $desktopGrouped) {
                    [$branch, $date] = explode('|', $key);

                    return [
                        'branch_code'   => $branch,
                        'branch_name'   => $branchNames->get($branch),
                        'bill_date'     => $date,
                        'desktop_app_count'   => $desktopGrouped->get($key, 0),
                        'pos_count'     => $posGrouped->get($key, 0),
                        'central_count' => $centralGrouped->get($key, 0),
                        'erp_count'     => $erpGrouped->get($key, 0),
                        'total_amount'  => round($amountGrouped->get($key, 0), 2),
                    ];
                })->sortByDesc('bill_date')->values();

            return response()->json([
                'success' => true,
                'errors'  => array_filter([
                    'pos_server'     => $posError,
                    'central_server' => $centralError,
                ]),
                'data' => $summary,
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'SERVER_ERROR',
                'message'    => $e->getMessage(),
            ], 500);
        }
    }

    // =========================================================================
    // GET /api/pos/bill-comparison/branch-invoices
    // Ek branch + date ke saare invoices, teeno jagah ka status ke saath
    // =========================================================================
    public function branchInvoices(Request $request)
    {
        try {
            $request->validate([
                'branch_code' => 'required|string',
                'bill_date'   => 'required|date',
                'fy_code'     => 'nullable|string',
            ]);

            $branchCode = $request->input('branch_code');
            $billDate   = $request->input('bill_date');
            $fyCode     = $request->input('fy_code') ?? $this->getFyCode($billDate);

            $posError = null;
            $posBills = [];
            $posConfig = $this->getApiConfig('POS_BILL_LIST');

            if ($posConfig) {
                try {
                    $posBills = $this->fetchFromServer($posConfig, [
                        'from'        => $billDate,
                        'to'          => $billDate,
                        'fy_code'     => $fyCode,
                        'branch_code' => $branchCode,
                    ]);
                } catch (\Throwable $e) {
                    $posError = $e->getMessage();
                }
            }

            $centralError = null;
            $centralBills = [];

            try {
                $centralBills = $this->fetchCentralBills($billDate, $billDate, $fyCode, $branchCode);
            } catch (\Throwable $e) {
                $centralError = $e->getMessage();
            }

            $posMap     = collect($posBills)->keyBy('invoice_no');
            $centralMap = collect($centralBills)->keyBy('invoice_no');

            $allInvoiceNos = $posMap->keys()->merge($centralMap->keys())->unique();

            $invoices = $allInvoiceNos->map(function ($invoiceNo) use ($posMap, $centralMap) {
                $posRow     = $posMap->get($invoiceNo);
                $centralRow = $centralMap->get($invoiceNo);

                $onPos     = !is_null($posRow);
                $onCentral = !is_null($centralRow);
                $onErp     = $onCentral && (int) ($centralRow['sync_status'] ?? 0) === 1;

                if ($onPos && !$onCentral) {
                    $status = 'pending';
                } elseif (!$onPos && $onCentral) {
                    $status = 'central_only';
                } elseif ($onCentral && !$onErp) {
                    $status = 'erp_pending';
                } else {
                    $status = 'synced';
                }

                return [
                    'invoice_no'        => $invoiceNo,
                    'branch_code'       => $posRow['branch_code']        ?? $centralRow['branch_code']        ?? null,
                    'terminal_code'     => $posRow['terminal_code']      ?? $centralRow['terminal_code']      ?? null,
                    'total_amount'      => $posRow['total_amount']       ?? $centralRow['total_amount']       ?? 0,
                    'total_qty'         => $posRow['total_qty']          ?? $centralRow['total_qty']          ?? 0,
                    'doc_type'          => $posRow['doc_type']           ?? $centralRow['doc_type']           ?? null,
                    'pos_bill_saved_at' => $posRow['pos_bill_saved_at']  ?? $centralRow['pos_bill_saved_at']  ?? null,
                    'erp_invoice_no'    => $centralRow['erp_invoice_no'] ?? null,
                    'sync_error'        => $centralRow['sync_error']    ?? null,
                    'on_pos'            => $onPos,
                    'on_central'        => $onCentral,
                    'on_erp'            => $onErp,
                    'status'            => $status,
                ];
            })->sortBy('pos_bill_saved_at')->values();

            return response()->json([
                'success' => true,
                'errors'  => array_filter([
                    'pos_server'     => $posError,
                    'central_server' => $centralError,
                ]),
                'data' => $invoices,
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'SERVER_ERROR',
                'message'    => $e->getMessage(),
            ], 500);
        }
    }
    public function invoiceItems(Request $request, string $invoiceNo)
    {
        try {
            $fyCode = $request->input('fy_code') ?? $this->getFyCode();

            // ── POS server se full bill detail (head + items + payments) ────
            $posError = null;
            $posItems = [];
            $posConfig = $this->getApiConfig('POS_BILL_LIST');

            if ($posConfig) {
                try {
                    $headers = json_decode($posConfig->default_headers ?? '{}', true) ?? [];
                    if ($posConfig->auth_type === 'API_KEY_HEADER' && $posConfig->api_key_name) {
                        $headers[$posConfig->api_key_name] = $posConfig->api_key_value;
                    } elseif ($posConfig->auth_type === 'ACCESS_KEY' && $posConfig->access_key) {
                        $headers['X-Access-Key'] = $posConfig->access_key;
                    }

                    $detailUrl = rtrim($posConfig->base_url, '/') . "/api/pos/bill-detail/{$invoiceNo}";

                    $detailResponse = Http::withHeaders($headers)
                        ->withOptions(['verify' => false])
                        ->timeout(30)
                        ->get($detailUrl, ['fy_code' => $fyCode]);

                    if ($detailResponse->successful()) {
                        $body = $detailResponse->json();
                        if ($body['success'] ?? false) {
                            $posItems = $body['data']['items'] ?? [];
                        } else {
                            $posError = $body['message'] ?? 'POS returned error';
                        }
                    } else {
                        $posError = "HTTP {$detailResponse->status()}";
                    }
                } catch (\Throwable $e) {
                    $posError = $e->getMessage();
                }
            }

            // ── Central server — apni DB se items directly ─────────────────
            $centralError = null;
            $centralItems = [];
            $tranTable = "sl_transaction{$fyCode}";

            try {
                if (!DB::getSchemaBuilder()->hasTable($tranTable)) {
                    throw new \RuntimeException("FY table missing: {$tranTable}");
                }
                $centralItems = DB::table($tranTable)
                    ->where('invoice_no', $invoiceNo)
                    ->get()
                    ->map(fn($r) => (array) $r)
                    ->toArray();
            } catch (\Throwable $e) {
                $centralError = $e->getMessage();
            }

            // ── Compare item-by-item (item_code wise) ───────────────────────
            $posMap     = collect($posItems)->keyBy('item_code');
            $centralMap = collect($centralItems)->keyBy('item_code');
            $allCodes   = $posMap->keys()->merge($centralMap->keys())->unique();

            $items = $allCodes->map(function ($itemCode) use ($posMap, $centralMap) {
                $p = $posMap->get($itemCode);
                $c = $centralMap->get($itemCode);

                $onPos     = !is_null($p);
                $onCentral = !is_null($c);

                $qtyMatch  = $onPos && $onCentral
                    ? ((float) $p['qty'] === (float) $c['qty'])
                    : false;
                $amtMatch  = $onPos && $onCentral
                    ? (abs((float) $p['subtotal'] - (float) $c['subtotal']) < 0.01)
                    : false;

                return [
                    'item_code'   => $itemCode,
                    'print_desc'  => $p['print_desc']  ?? $c['print_desc']  ?? null,
                    'pos_qty'     => $p['qty']          ?? null,
                    'central_qty' => $c['qty']          ?? null,
                    'pos_amount'  => $p['subtotal']     ?? null,
                    'central_amount' => $c['subtotal']  ?? null,
                    'on_pos'      => $onPos,
                    'on_central'  => $onCentral,
                    'qty_match'   => $qtyMatch,
                    'amount_match'=> $amtMatch,
                    'status'      => (!$onPos || !$onCentral) ? 'missing' : (($qtyMatch && $amtMatch) ? 'matched' : 'mismatch'),
                ];
            })->values();

            return response()->json([
                'success' => true,
                'invoice_no' => $invoiceNo,
                'errors' => array_filter([
                    'pos_server'     => $posError,
                    'central_server' => $centralError,
                ]),
                'summary' => [
                    'total_items' => $items->count(),
                    'matched'     => $items->where('status', 'matched')->count(),
                    'mismatch'    => $items->where('status', 'mismatch')->count(),
                    'missing'     => $items->where('status', 'missing')->count(),
                ],
                'items' => $items,
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'SERVER_ERROR',
                'message'    => $e->getMessage(),
            ], 500);
        }
    }
    /**
     * Central DB se ek date range ke bills fetch karta hai (array of assoc arrays)
     */
    private function fetchCentralBills(string $from, string $to, string $fyCode, ?string $branchCode = null): array
    {
        $fromTs    = Carbon::parse($from)->startOfDay()->format('Y-m-d H:i:s');
        $toTs      = Carbon::parse($to)->endOfDay()->format('Y-m-d H:i:s');
        $headTable = "sl_head{$fyCode}";

        if (!DB::getSchemaBuilder()->hasTable($headTable)) {
            throw new \RuntimeException("FY table missing: {$headTable}");
        }

        $columns = [
            'invoice_no', 'branch_code', 'terminal_code',
            'total_amount', 'total_qty', 'total_discount',
            'total_tax', 'synced', 'sync_status',
            'erp_invoice_no', 'sync_error',
            'doc_type', 'pos_bill_saved_at', 'created_at','mod',
        ];

        $query = DB::table($headTable)
            ->select($columns)
            ->whereBetween('pos_bill_saved_at', [$fromTs, $toTs])
            ->orderBy('pos_bill_saved_at', 'asc');

        if ($branchCode) {
            $query->where('branch_code', $branchCode);
        }

        return array_map(fn($r) => (array) $r, $query->get()->toArray());
    }

    public function resync(Request $request, string $invoiceNo)
    {
        try {
            $fyCode    = $request->input('fy_code') ?? $this->getFyCode();
            $headTable = "sl_head{$fyCode}";
            $tranTable = "sl_transaction{$fyCode}";
            $mpmTable  = "sl_mpm{$fyCode}";

            foreach ([$headTable, $tranTable, $mpmTable] as $t) {
                if (!DB::getSchemaBuilder()->hasTable($t)) {
                    return response()->json([
                        'success' => false,
                        'message' => "FY table missing: {$t}",
                    ], 500);
                }
            }

            // Central pe already exist karta hai?
            $exists = DB::table($headTable)
                ->where('invoice_no', $invoiceNo)
                ->exists();

            if ($exists) {
                return response()->json([
                    'success' => true,
                    'message' => 'Invoice already exists on central server',
                ]);
            }

            // POS server se full detail fetch karo
            $posConfig = $this->getApiConfig('POS_BILL_LIST');
            if (!$posConfig) {
                return response()->json([
                    'success' => false,
                    'message' => 'POS_BILL_LIST config not found in api_configs',
                ], 500);
            }

            $posBaseUrl = rtrim($posConfig->base_url, '/');
            $headers    = json_decode($posConfig->default_headers ?? '{}', true) ?? [];

            if ($posConfig->auth_type === 'API_KEY_HEADER' && $posConfig->api_key_name) {
                $headers[$posConfig->api_key_name] = $posConfig->api_key_value;
            } elseif ($posConfig->auth_type === 'ACCESS_KEY' && $posConfig->access_key) {
                $headers['X-Access-Key'] = $posConfig->access_key;
            }

            $detailUrl = "{$posBaseUrl}/api/pos/bill-detail/{$invoiceNo}";

            $detailResponse = Http::withHeaders($headers)
                ->withOptions(['verify' => false])  // SSL skip — internal call
                ->timeout(30)
                ->get($detailUrl, ['fy_code' => $fyCode]);

            if (!$detailResponse->successful()) {
                return response()->json([
                    'success' => false,
                    'message' => "POS server se detail fetch failed: HTTP {$detailResponse->status()} — {$detailResponse->body()}",
                ], 500);
            }

            $detail = $detailResponse->json();

            if (!($detail['success'] ?? false)) {
                return response()->json([
                    'success' => false,
                    'message' => 'POS server returned error: ' . ($detail['message'] ?? 'Unknown'),
                ], 500);
            }

            $payload = $detail['data'];

            if (empty($payload['head']) || empty($payload['items']) || empty($payload['payments'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'POS server se incomplete payload mila (head/items/payments missing)',
                ], 422);
            }

            DB::transaction(function () use ($payload, $headTable, $tranTable, $mpmTable, $invoiceNo) {

                // Double check inside transaction
                if (DB::table($headTable)->where('invoice_no', $invoiceNo)->exists()) {
                    return;
                }

                // id remove karo — SQL Server identity column hai, explicit insert allowed nahi
                $head = collect($payload['head'])->except(['id'])->toArray();
                DB::table($headTable)->insert($head);

                foreach ($payload['items'] as $item) {
                    $item = collect($item)->except(['id'])->toArray();
                    DB::table($tranTable)->insert($item);
                }

                foreach ($payload['payments'] as $payment) {
                    $payment = collect($payment)->except(['id'])->toArray();
                    DB::table($mpmTable)->insert($payment);
                }
            });

            return response()->json([
                'success' => true,
                'message' => "Invoice {$invoiceNo} successfully synced to central",
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'SERVER_ERROR',
                'message'    => $e->getMessage(),
            ], 500);
        }
    }

    // =========================================================================
    // POST /api/pos/bill-comparison/resync-bulk
    // Max 50 invoices ek saath — POS -> Central
    // =========================================================================
    public function resyncBulk(Request $request)
    {
        return $this->bulkRun($request, fn($req, $invoiceNo) => $this->resync($req, $invoiceNo));
    }

    // Alias kept for the new frontend naming — same POS -> Central flow as resyncBulk()
    public function syncToCentral(Request $request)
    {
        return $this->resyncBulk($request);
    }

    // =========================================================================
    // POST /api/pos/bill-comparison/sync-to-erp
    // Max 50 invoices ek saath — Central -> ERP/Oracle ADB
    // Dispatches the existing ProcessSaleOrderAndBill job synchronously per
    // invoice so success/failure can be reported back per bill (see
    // erp-sync-pipeline notes — adjust job constructor args to match).
    // =========================================================================
    public function syncToErp(Request $request)
    {
        return $this->bulkRun($request, function ($req, $invoiceNo) {
            $fyCode    = $req->input('fy_code') ?? $this->getFyCode();
            $headTable = "sl_head{$fyCode}";

            if (!DB::getSchemaBuilder()->hasTable($headTable)) {
                return response()->json(['success' => false, 'message' => "FY table missing: {$headTable}"], 500);
            }

            $bill = DB::table($headTable)->where('invoice_no', $invoiceNo)->first();

            if (!$bill) {
                return response()->json(['success' => false, 'message' => 'Invoice not found on central server'], 404);
            }

            if ((int) $bill->sync_status === 1) {
                return response()->json(['success' => true, 'message' => 'Already synced to ERP']);
            }

            try {
                // TODO: confirm job constructor signature against your
                // actual ProcessSaleOrderAndBill / ProcessSaleBill class.
                \App\Jobs\ProcessSaleOrderAndBill::dispatchSync($invoiceNo, $fyCode);

                DB::table($headTable)
                    ->where('invoice_no', $invoiceNo)
                    ->update(['sync_status' => 1]);

                return response()->json([
                    'success' => true,
                    'message' => "Invoice {$invoiceNo} successfully synced to ERP",
                ]);
            } catch (\Throwable $e) {
                return response()->json([
                    'success' => false,
                    'message' => "ERP sync failed: " . $e->getMessage(),
                ], 500);
            }
        });
    }

    /**
     * Shared "run this per-invoice callback over a validated bulk list" helper,
     * used by resyncBulk()/syncToCentral() and syncToErp().
     */
    private function bulkRun(Request $request, \Closure $perInvoice)
    {
        try {
            $request->validate([
                'invoice_nos'   => 'required|array|min:1|max:50',
                'invoice_nos.*' => 'required|string',
                'fy_code'       => 'nullable|string',
            ]);

            $invoiceNos = $request->input('invoice_nos');
            $fyCode     = $request->input('fy_code') ?? $this->getFyCode();
            $results    = [];

            foreach ($invoiceNos as $invoiceNo) {
                try {
                    $fakeRequest = new Request(['fy_code' => $fyCode]);
                    $response    = $perInvoice($fakeRequest, $invoiceNo);
                    $body        = json_decode($response->getContent(), true);

                    $results[] = [
                        'invoice_no' => $invoiceNo,
                        'success'    => $body['success'] ?? false,
                        'message'    => $body['message'] ?? '',
                    ];
                } catch (\Throwable $e) {
                    $results[] = [
                        'invoice_no' => $invoiceNo,
                        'success'    => false,
                        'message'    => $e->getMessage(),
                    ];
                }
            }

            $successCount = collect($results)->where('success', true)->count();

            return response()->json([
                'success' => true,
                'summary' => [
                    'total'   => count($results),
                    'success' => $successCount,
                    'failed'  => count($results) - $successCount,
                ],
                'results' => $results,
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'SERVER_ERROR',
                'message'    => $e->getMessage(),
            ], 500);
        }
    }
    public function payload(Request $request, string $invoiceNo, SaleBillPayloadService $payloadService)
    {
        try {
            $fyCode  = $request->input('fy_code') ?? $this->getFyCode();
            $payload = $payloadService->buildFromInvoice($invoiceNo, $fyCode);

            return response()->json([
                'success'    => true,
                'invoice_no' => $invoiceNo,
                'fy_code'    => $fyCode,
                'payload'    => $payload,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    // POST /api/pos/bill-comparison/{invoiceNo}/push-to-erp
    // Body: { "payload": {...edited json...}, "fy_code": "20262027" }
    public function pushToErp(Request $request, string $invoiceNo, ApiConfigService $apiConfigService)
    {
        try {
            $request->validate([
                'payload' => 'required|array',
                'fy_code' => 'nullable|string',
            ]);

            $fyCode  = $request->input('fy_code') ?? $this->getFyCode();
            $payload = $request->input('payload');

            $result = $apiConfigService->call('ERP_SALE_BILL', $payload);

            if (!($result['success'] ?? false)) {
                return response()->json([
                    'success' => false,
                    'message' => 'ERP HTTP error',
                    'raw_response' => $result['response'] ?? null,
                ], 502);
            }

            $response = $result['response'];

            if (!($response['Status'] ?? false)) {
                return response()->json([
                    'success' => false,
                    'message' => $response['Message'] ?? 'ERP rejected the bill',
                    'raw_response' => $response,
                ], 422);
            }

            // ── ERP ne accept kiya — sl_head update, ProcessSaleBill jaisa hi ──
            $headTable = "sl_head{$fyCode}";

            if (DB::getSchemaBuilder()->hasTable($headTable)) {
                DB::table($headTable)->where('invoice_no', $invoiceNo)->update([
                    'erp_invoice_no'      => $response['Invoice_No'] ?? null,
                    'erp_bill_code'       => $response['LastSavedCode'] ?? null,
                    'erp_bill_message'    => $response['Message'] ?? null,
                    'erp_bill_status'     => 1,
                    'erp_bill_print_file' => $response['PrintFile'] ?? null,
                    'synced'              => 1,
                    'sync_status'         => 1,
                    'sync_retry'          => 0,
                    'sync_error'          => null,
                    'sync_locked'         => 0,
                    'sync_locked_at'      => null,
                    'last_sync_at'        => now(),
                    'updated_at'          => now(),
                ]);
            }

            return response()->json([
                'success'        => true,
                'message'        => "Invoice {$invoiceNo} pushed to ERP successfully",
                'erp_invoice_no' => $response['Invoice_No'] ?? null,
                'raw_response'   => $response,
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'SERVER_ERROR',
                'message'    => $e->getMessage(),
            ], 500);
        }
    }
    public function maxInvoiceNo(Request $request)
    {
        try {
            $request->validate([
                'branch_code'   => 'required|string',
                'terminal_code' => 'required|string',
                'fy_code'       => 'required|string',
                'doc_type'      => 'required|string',
            ]);

            $branchCode   = $request->input('branch_code');
            $terminalCode = $request->input('terminal_code');
            $fyCode       = $request->input('fy_code');
            $docType      = $request->input('doc_type');

            $headTable = "sl_head{$fyCode}";

            $emptyResponse = [
                'branch_code'    => $branchCode,
                'terminal_code'  => $terminalCode,
                'fy_code'        => $fyCode,
                'doc_type'       => $docType,
                'max_invoice_no' => null,
                'max_seq_number' => 0,
            ];

            if (!DB::getSchemaBuilder()->hasTable($headTable)) {
                return response()->json(['success' => true, 'data' => $emptyResponse]);
            }

            // ── MSSQL: RIGHT(invoice_no, 6) ko INT cast karke numeric-safe
            // sort karo — string sort se "099999" > "100000" jaisi galti ho
            // sakti thi. ──────────────────────────────────────────────────
            $maxInvoiceNo = DB::table($headTable)
                ->where('branch_code', $branchCode)
                ->where('terminal_code', $terminalCode)
                ->where('doc_type', $docType)
                ->whereRaw('LEN(invoice_no) >= 6')
                ->orderByRaw('CAST(RIGHT(invoice_no, 6) AS INT) DESC')
                ->value('invoice_no');

            $maxSeqNumber = $maxInvoiceNo ? (int) substr($maxInvoiceNo, -6) : 0;

            return response()->json([
                'success' => true,
                'data' => [
                    'branch_code'    => $branchCode,
                    'terminal_code'  => $terminalCode,
                    'fy_code'        => $fyCode,
                    'doc_type'       => $docType,
                    'max_invoice_no' => $maxInvoiceNo,
                    'max_seq_number' => $maxSeqNumber,
                ],
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'SERVER_ERROR',
                'message'    => $e->getMessage(),
            ], 500);
        }
    }
    public function reconcileInvoiceSeries(Request $request)
    {
        try {
            $request->validate([
                'branch_code'   => 'required|string',
                'terminal_code' => 'required|string',
                'fy_code'       => 'required|string',
                'doc_type'      => 'required|string',
            ]);

            $branchCode   = $request->input('branch_code');
            $terminalCode = $request->input('terminal_code');
            $fyCode       = $request->input('fy_code');
            $docType      = $request->input('doc_type');

            // ── Central ka apna max — seedha internal call, no HTTP hop ────────
            $centralMaxRequest = new Request([
                'branch_code'   => $branchCode,
                'terminal_code' => $terminalCode,
                'fy_code'       => $fyCode,
                'doc_type'      => $docType,
            ]);
            $centralBody   = json_decode($this->maxInvoiceNo($centralMaxRequest)->getContent(), true);
            $centralMaxSeq = $centralBody['data']['max_seq_number'] ?? 0;
            $centralMaxNo  = $centralBody['data']['max_invoice_no'] ?? null;

            // ── POS server ka max — HTTP call, POS_BILL_LIST config reuse karke
            // sirf path override kiya (same base_url/auth, alag lightweight route). ──
            $posError  = null;
            $posMaxSeq = 0;
            $posMaxNo  = null;

            $posConfig = $this->getApiConfig('POS_BILL_LIST');
            if ($posConfig) {
                try {
                    $posData = $this->fetchFromServer(
                        $posConfig,
                        [
                            'branch_code'   => $branchCode,
                            'terminal_code' => $terminalCode,
                            'fy_code'       => $fyCode,
                            'doc_type'      => $docType,
                        ],
                        '/api/pos/bill-comparison/max-invoice-no' // ← POS server pe bhi yahi controller/route hona chahiye
                    );

                    $posMaxSeq = $posData['max_seq_number'] ?? 0;
                    $posMaxNo  = $posData['max_invoice_no'] ?? null;
                } catch (\Throwable $e) {
                    $posError = $e->getMessage();
                }
            } else {
                $posError = 'POS_BILL_LIST config api_configs mein nahi mila';
            }

            // ── Jo bhi bada ho wahi final — POS down/error ho to bhi Central
            // apne max ke saath aage badh sakta hai (safe default). ───────────
            $finalSeq       = max($centralMaxSeq, $posMaxSeq);
            $finalInvoiceNo = ($posMaxSeq > $centralMaxSeq) ? $posMaxNo : $centralMaxNo;

            // ── invoice_series (Central) turant update — user_id se independent,
            // sirf branch+terminal+fy+doc_type pe. NOTE: agar table abhi bhi
            // user_id ke saath unique hai, ye updateOrInsert us index se clash
            // kar sakta hai — us case mein pehle schema migration chahiye
            // (unique key se user_id hatana), jaisa humne pehle discuss kiya tha. ──
            $updated = false;
            if (DB::getSchemaBuilder()->hasTable('invoice_series')) {
                DB::table('invoice_series')->updateOrInsert(
                    [
                        'branch_code'   => $branchCode,
                        'terminal_code' => $terminalCode,
                        'fy_code'       => $fyCode,
                        'doc_type'      => $docType,
                    ],
                    [
                        'current_number' => $finalSeq,
                        'updated_at'     => now(),
                    ]
                );
                $updated = true;
            }

            return response()->json([
                'success' => true,
                'errors'  => array_filter(['pos_server' => $posError]),
                'data' => [
                    'branch_code'            => $branchCode,
                    'terminal_code'          => $terminalCode,
                    'fy_code'                => $fyCode,
                    'doc_type'               => $docType,
                    'central_max_seq'        => $centralMaxSeq,
                    'central_max_invoice'    => $centralMaxNo,
                    'pos_max_seq'            => $posMaxSeq,
                    'pos_max_invoice'        => $posMaxNo,
                    'final_max_seq'          => $finalSeq,
                    'final_max_invoice'      => $finalInvoiceNo,
                    'next_number'            => $finalSeq + 1,
                    'invoice_series_updated' => $updated,
                ],
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'SERVER_ERROR',
                'message'    => $e->getMessage(),
            ], 500);
        }
    }
}