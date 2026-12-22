<?php

namespace App\Services\Pcm\Fusion;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** REST implementation. Paths come from config/pcm.php; adapt payload mapping once Trangile shares the contract. */
class HttpFusionClient implements FusionClient
{
    public function __construct(private array $cfg) {}

    private function http()
    {
        return Http::baseUrl(rtrim((string) $this->cfg['base_url'], '/'))
            ->withBasicAuth((string) $this->cfg['username'], (string) $this->cfg['password'])
            ->timeout($this->cfg['timeout'])->acceptJson()->retry(2, 2000);
    }

    public function fetchBalances(): array
    {
        $res = $this->http()->get($this->cfg['balance_path'], ['ledger' => $this->cfg['ledger']]);
        if (! $res->successful()) {
            throw new RuntimeException('Fusion balance sync failed: HTTP ' . $res->status() . ' ' . $res->body());
        }

        return array_map(fn ($r) => [
            'cost_center' => (string) $r['cost_center'],
            'balance'     => (float) $r['balance'],
            'as_of'       => (string) ($r['as_of'] ?? now()->toDateString()),
        ], $res->json('items', []));
    }

    public function postJournal(array $journal): array
    {
        $res = $this->http()->post($this->cfg['journal_path'], $journal + ['ledger' => $this->cfg['ledger']]);

        return ['accepted' => $res->successful(), 'message' => $res->successful() ? null : mb_substr($res->body(), 0, 500)];
    }

    public function fetchStatuses(array $references): array
    {
        $out = [];
        foreach (array_chunk($references, 200) as $chunk) {
            $res = $this->http()->post($this->cfg['status_path'], ['references' => $chunk]);
            if (! $res->successful()) {
                throw new RuntimeException('Fusion status sync failed: HTTP ' . $res->status());
            }
            foreach ($res->json('items', []) as $r) {
                $out[$r['reference']] = ['status' => $r['status'], 'doc_no' => $r['doc_no'] ?? null, 'message' => $r['message'] ?? null];
            }
        }

        return $out;
    }
}
