<?php

namespace App\Services\Pcm\Fusion;

/**
 * File-based stand-in for Fusion so the whole flow can be tested without Fusion.
 * Balance = issued per cost center - posted journals. Use artisan pcm:mock-fusion to issue / approve.
 */
class MockFusionClient implements FusionClient
{
    public function __construct(private string $file) {}

    public function load(): array
    {
        return is_file($this->file) ? json_decode(file_get_contents($this->file), true) : ['issued' => [], 'journals' => []];
    }

    public function save(array $s): void
    {
        file_put_contents($this->file, json_encode($s, JSON_PRETTY_PRINT));
    }

    public function fetchBalances(): array
    {
        $s = $this->load();
        $out = [];
        foreach ($s['issued'] as $cc => $amt) {
            $posted = 0;
            foreach ($s['journals'] as $j) {
                if ($j['cost_center'] === $cc && $j['status'] === 'POSTED') {
                    $posted += $j['amount'];
                }
            }
            $out[] = ['cost_center' => $cc, 'balance' => round($amt - $posted, 2), 'as_of' => date('Y-m-d')];
        }

        return $out;
    }

    public function postJournal(array $journal): array
    {
        $s = $this->load();
        foreach ($journal['lines'] as $l) {
            if (($l['credit'] ?? 0) > 0 && ($l['side'] ?? '') === 'PETTY_CASH') {
                $s['journals'][$l['reference']] = ['cost_center' => $l['cost_center'], 'amount' => $l['credit'], 'status' => 'PENDING', 'doc_no' => null];
            }
        }
        $this->save($s);

        return ['accepted' => true, 'message' => null];
    }

    public function fetchStatuses(array $references): array
    {
        $s = $this->load();
        $out = [];
        foreach ($references as $ref) {
            if (isset($s['journals'][$ref])) {
                $j = $s['journals'][$ref];
                $out[$ref] = ['status' => $j['status'], 'doc_no' => $j['doc_no'], 'message' => $j['message'] ?? null];
            }
        }

        return $out;
    }
}
