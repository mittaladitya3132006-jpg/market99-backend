<?php

namespace App\Services\Pcm\Fusion;

/**
 * Contract between PCM and Oracle Fusion. Final endpoints/payloads to be confirmed with Trangile.
 */
interface FusionClient
{
    /** I1: [['cost_center' => 'CC-ST001', 'balance' => 15000.00, 'as_of' => '2026-10-15'], ...] */
    public function fetchBalances(): array;

    /**
     * I2 / I4: create an UNPOSTED journal (Finance approves it in Fusion).
     * $journal = ['batch_ref' => string, 'accounting_date' => 'Y-m-d', 'source' => , 'category' => , 'lines' => [
     *     ['reference' => LINE_REF, 'cost_center' => , 'account' => , 'debit' => , 'credit' => , 'description' => ], ...]]
     * Returns ['accepted' => bool, 'message' => ?string]
     */
    public function postJournal(array $journal): array;

    /** I3: [reference => ['status' => 'POSTED'|'REJECTED'|'PENDING', 'doc_no' => ?string, 'message' => ?string]] */
    public function fetchStatuses(array $references): array;
}
