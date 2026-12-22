<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ApiConfigService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;

class PosSyncWorkerController extends Controller
{
    public function __construct(
        protected ApiConfigService $apiConfigService
    ) {}

    /**
     * Live status of the pos-sync-worker (Supervisor-managed) + how many
     * jobs are currently waiting in the pos_sync Redis queue.
     *
     * IMPORTANT: two different naming schemes —
     *   - Supervisor process name needs "group:process_00" format
     *     (Supervisor's own internal numbering).
     *   - The Redis QUEUE name (pos_sync) is what ->onQueue('pos_sync')
     *     used in the job — NO _00 suffix, ever.
     */
    public function workerStatus(): JsonResponse
    {
        $worker = [
            'name'   => 'pos-sync-worker:pos-sync-worker_00',
            'state'  => 'UNKNOWN',
            'pid'    => null,
            'uptime' => null,
        ];

        try {
            $process = new Process(['sudo', '/usr/bin/supervisorctl', 'status', 'pos-sync-worker:pos-sync-worker_00']);
            $process->run();

            $output = trim($process->getOutput());

            if ($output && preg_match('/(RUNNING|STOPPED|FATAL|STARTING|BACKOFF|EXITED)/', $output, $stateMatch)) {
                $worker['state'] = $stateMatch[1];

                if (preg_match('/pid (\d+), uptime ([\d:]+)/', $output, $m)) {
                    $worker['pid']    = (int) $m[1];
                    $worker['uptime'] = $m[2];
                }
            }
        } catch (\Throwable $e) {
            $worker['state'] = 'ERROR';
            $worker['error'] = $e->getMessage();
        }

        $pendingJobs = 0;
        $failedJobsCount = 0;

        try {
            $pendingJobs = Queue::connection('redis')->size('pos_sync');
        } catch (\Throwable $e) {
            // leave as 0 if redis check fails — worker status above is the primary signal
        }

        try {
            $failedJobsCount = DB::table('failed_jobs')
                ->where('queue', 'pos_sync')
                ->count();
        } catch (\Throwable $e) {
            // failed_jobs table may not exist yet
        }

        return response()->json([
            'success' => true,
            'worker' => $worker,
            'pending_jobs' => $pendingJobs,
            'failed_jobs_count' => $failedJobsCount,
        ]);
    }

    /**
     * Combined dashboard: this server's own pos-sync-worker (checked
     * directly) + POS Server's two workers (fetched over HTTP via the
     * environment-aware api_configs entry POS_WORKER_STATUS — so this
     * automatically points at the right POS Server whether running on
     * this test box (127.0.0.1) or production (separate machine).
     */
    public function dashboard(): JsonResponse
    {
        $centralStatus = $this->workerStatus()->getData(true);

        $posStatus = null;
        $posError = null;

        try {
            $result = $this->apiConfigService->call('POS_WORKER_STATUS');

            if ($result['success'] ?? false) {
                $posStatus = $result['response']['workers'] ?? null;
            } else {
                $posError = $result['message'] ?? 'POS Server status fetch failed';
            }
        } catch (\Throwable $e) {
            $posError = $e->getMessage();
        }

        return response()->json([
            'success' => true,
            'central' => [
                'pos_sync' => array_merge(
                    $centralStatus['worker'],
                    [
                        'pending_jobs' => $centralStatus['pending_jobs'],
                        'failed_jobs_count' => $centralStatus['failed_jobs_count'],
                    ]
                ),
            ],
            'pos_server' => $posStatus,
            'pos_server_error' => $posError,
        ]);
    }

    /**
     * Recent sync activity — successful inserts (from sl_head, since
     * ProcessPosTransactionSync writes there) + failed jobs for pos_sync.
     */
    public function history(Request $request): JsonResponse
    {
        $limit = (int) ($request->input('limit') ?? 50);
        if ($limit <= 0 || $limit > 200) $limit = 50;

        $fyCode = preg_replace('/\D/', '', (string) $request->input('fy_code', ''));
        if (strlen($fyCode) !== 8) {
            $year = (int) date('Y');
            $month = (int) date('m');
            $fyStart = $month >= 4 ? $year : $year - 1;
            $fyCode = $fyStart . ($fyStart + 1);
        }

        $headTable = "sl_head{$fyCode}";
        $synced = [];

        if (DB::getSchemaBuilder()->hasTable($headTable)) {
            $synced = DB::table($headTable)
                ->select('invoice_no', 'branch_code', 'terminal_code', 'total_amount', 'pos_bill_saved_at', 'created_at')
                ->orderByDesc('id')
                ->limit($limit)
                ->get();
        }

        $failed = DB::table('failed_jobs')
            ->where('queue', 'pos_sync')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'payload', 'exception', 'failed_at']);

        $failed = $failed->map(function ($row) {
            $invoiceNo = null;
            try {
                $payload = json_decode($row->payload, true);
                $commandData = $payload['data']['command'] ?? null;
                if ($commandData && preg_match('/"invoice_no";s:\d+:"([^"]+)"/', $commandData, $m)) {
                    $invoiceNo = $m[1];
                }
            } catch (\Throwable $e) {
            }

            return [
                'id' => $row->id,
                'invoice_no' => $invoiceNo,
                'failed_at' => $row->failed_at,
                'error_excerpt' => str($row->exception)->limit(300)->toString(),
            ];
        });

        return response()->json([
            'success' => true,
            'fy_code' => $fyCode,
            'synced' => $synced,
            'failed' => $failed,
        ]);
    }
}