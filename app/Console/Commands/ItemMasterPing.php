<?php

namespace App\Console\Commands;

use App\Services\ApiConfigService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Throwable;

/**
 * php artisan item-master:ping [--times=3] [--pause=3]
 *
 * Calls the .tech item master API from THIS server the same way the sync does (same ApiConfigService, same key from the
 * API config), but asks for ONE row only and saves nothing. Use it to see whether .tech is reachable and why not.
 */
class ItemMasterPing extends Command
{
    protected $signature = 'item-master:ping {--times=3 : how many attempts (1-20)} {--pause=3 : seconds between attempts (0-60)}';

    protected $description = 'Check the .tech item master API from this server (same call as the sync, 1 row, nothing is saved)';

    public function handle(ApiConfigService $api): int
    {
        $times = max(1, min(20, (int) $this->option('times')));
        $pause = max(0, min(60, (int) $this->option('pause')));
        $after = Carbon::now()->subDay()->format('Y-m-d H:i:s');

        $ok = 0;
        $fail = 0;
        $secsList = [];

        for ($i = 1; $i <= $times; $i++) {
            $t0 = microtime(true);
            try {
                $res = $api->call('ITEM_MASTER_SYNC', ['last_id' => 0, 'limit' => 1, 'updated_after' => $after]);
            } catch (Throwable $e) {
                $res = ['success' => false, 'message' => $e->getMessage()];
            }
            $secs = round(microtime(true) - $t0, 2);
            $secsList[] = $secs;
            $stamp = Carbon::now()->format('H:i:s');

            $json = $res['response'] ?? null;

            if (($res['success'] ?? false) && is_array($json) && ($json['success'] ?? false) === true) {
                $ok++;
                $this->info(sprintf(
                    '[%s] #%d OK    %ss  mode=%s  count=%s  updated_after_used=%s  server_time=%s',
                    $stamp, $i, $secs, $json['mode'] ?? '?', $json['count'] ?? '?',
                    ($json['updated_after_used'] ?? null) === null ? 'null' : $json['updated_after_used'], $json['server_time'] ?? '?'
                ));
                if (array_key_exists('updated_after_used', $json) && $json['updated_after_used'] === null) {
                    $this->warn('        the API did not apply "updated_after": the incremental filter is not working');
                }
            } else {
                $fail++;
                $message = (string) ($res['message'] ?? (is_array($json) ? ($json['message'] ?? '') : '') ?: 'unknown error');
                $status  = (int) ($res['status_code'] ?? 0);
                $this->error(sprintf('[%s] #%d FAIL  %ss  HTTP %s  %s', $stamp, $i, $secs, $status ?: '-', substr($message, 0, 220)));
                $this->line('        -> ' . $this->explain($message, $status));
            }

            if ($i < $times && $pause > 0) {
                sleep($pause);
            }
        }

        $this->line('');
        $this->line(sprintf('%d attempt(s): %d OK, %d FAIL, average %ss, slowest %ss', $times, $ok, $fail, round(array_sum($secsList) / max(1, count($secsList)), 2), max($secsList)));
        if ($ok > 0 && $fail > 0) {
            $this->warn('Works only sometimes: that points to a ban / rate limit / firewall for this server\'s IP, or an unstable .tech server, not to the sync code.');
        }

        return $fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function explain(string $message, int $status): string
    {
        $m = strtolower($message);

        if (str_contains($m, 'curl error 35') || str_contains($m, 'ssl') || str_contains($m, 'handshake')) {
            return 'TLS handshake failed: the .tech server\'s SSL, or a firewall / ban for this server\'s IP (not a code problem)';
        }
        if (str_contains($m, 'curl error 28') || str_contains($m, 'timed out')) {
            return 'timed out: .tech or the route to it is not answering (firewall / ban / overloaded server)';
        }
        if (str_contains($m, 'curl error 6') || str_contains($m, 'could not resolve')) {
            return 'DNS: this server cannot resolve the .tech name';
        }
        if (str_contains($m, 'curl error 7') || str_contains($m, 'refused')) {
            return 'connection refused: the web server on .tech is down or the port is closed';
        }
        if (str_contains($m, 'config not found')) {
            return 'the API config ITEM_MASTER_SYNC is missing on this server';
        }

        return match (true) {
            $status === 401 => 'the access key was refused: check the key in the API config',
            $status === 403 => 'blocked (firewall, ModSecurity or an IP allow-list on .tech)',
            $status === 404 => 'the API address is wrong (404)',
            $status === 429 => 'too many requests: .tech is rate limiting this server',
            $status >= 500 => 'error on the .tech server',
            default => 'see the message above',
        };
    }
}