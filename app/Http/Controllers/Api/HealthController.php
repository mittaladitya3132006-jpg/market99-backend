<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

class HealthController extends Controller
{
    /**
     * Terminal polling ke liye: DB / Redis / disk kuch touch nahi karta.
     * Response keys (app, timestamp) pehle jaisi hi hain.
     */
    public function index()
    {
        return response()->json([
            'app' => 'ok',
            'timestamp' => now(),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Purana bhaari check. Sirf kabhi-kabhi, authenticated use ke liye.
     */
    public function full()
    {
        $start = microtime(true);

        $response = [
            'app' => 'ok',
            'timestamp' => now(),

            'system' => $this->systemInfo(),
            'cpu_load' => $this->cpuLoad(),
            'memory' => $this->memoryUsage(),
            'disk' => $this->diskUsage(),

            'database' => [
                'mysql' => $this->checkDb('mysql'),
                'mssql' => $this->checkDb('sqlsrv'),
            ],

            'redis' => $this->checkRedis(),

            'queue' => $this->queueStatus(),

            'uptime' => $this->uptime(),
        ];

        $response['latency_ms'] = round((microtime(true) - $start) * 1000, 2);

        return response()->json($response);
    }

    /* ---------------- SYSTEM INFO ---------------- */
    private function systemInfo()
    {
        return [
            'php_version' => PHP_VERSION,
            'os' => PHP_OS_FAMILY,
            'server_software' => $_SERVER['SERVER_SOFTWARE'] ?? null,
            'timezone' => date_default_timezone_get(),
        ];
    }

    /* ---------------- CPU LOAD ---------------- */
    private function cpuLoad()
    {
        if (function_exists('sys_getloadavg')) {
            $load = sys_getloadavg();

            return [
                '1min' => $load[0] ?? null,
                '5min' => $load[1] ?? null,
                '15min' => $load[2] ?? null,
            ];
        }

        return null;
    }

    /* ---------------- MEMORY ---------------- */
    private function memoryUsage()
    {
        return [
            'used_mb' => round(memory_get_usage(true) / 1024 / 1024, 2),
            'peak_mb' => round(memory_get_peak_usage(true) / 1024 / 1024, 2),
            'limit' => ini_get('memory_limit'),
        ];
    }

    /* ---------------- DISK ---------------- */
    private function diskUsage()
    {
        $path = base_path();
        $total = disk_total_space($path);
        $free = disk_free_space($path);

        return [
            'total_gb' => round($total / 1024 / 1024 / 1024, 2),
            'free_gb' => round($free / 1024 / 1024 / 1024, 2),
            'used_percent' => round((1 - $free / $total) * 100, 2),
        ];
    }

    /* ---------------- DATABASE ---------------- */
    private function checkDb($connection)
    {
        try {
            $start = microtime(true);
            DB::connection($connection)->getPdo();

            return [
                'status' => 'ok',
                'latency_ms' => round((microtime(true) - $start) * 1000, 2),
            ];
        } catch (\Exception $e) {
            return [
                'status' => 'failed',
                'error' => $e->getMessage(),
            ];
        }
    }

    /* ---------------- REDIS ---------------- */
    private function checkRedis()
    {
        try {
            $start = microtime(true);
            Redis::ping();

            return [
                'status' => 'ok',
                'latency_ms' => round((microtime(true) - $start) * 1000, 2),
            ];
        } catch (\Exception $e) {
            return [
                'status' => 'failed',
                'error' => $e->getMessage(),
            ];
        }
    }

    /* ---------------- QUEUE STATUS ---------------- */
    private function queueStatus()
    {
        try {
            return [
                'failed_jobs' => DB::table('failed_jobs')->count(),
                'pending_jobs_estimate' => Cache::get('queue_pending_estimate', 0),
            ];
        } catch (\Exception $e) {
            return [
                'error' => $e->getMessage(),
            ];
        }
    }

    /* ---------------- UPTIME ---------------- */
    private function uptime()
    {
        try {
            if (PHP_OS_FAMILY === 'Linux') {
                $uptime = file_get_contents('/proc/uptime');
                $seconds = (int) floatval(explode(' ', $uptime)[0]);

                return [
                    'seconds' => $seconds,
                    'human' => gmdate('H:i:s', $seconds),
                ];
            }

            return null;
        } catch (\Exception $e) {
            return null;
        }
    }
}