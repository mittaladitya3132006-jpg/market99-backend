<?php

namespace App\Services\Oracle;

use Illuminate\Http\Client\Response;

/**
 * Oracle receiving calls — sab api_configs table se, StoreReceiptApiService ke through.
 * Logging ApiCallLogger (api_call_logs) me apne aap hoti hai.
 *
 *   ORACLE_RCV_RECEIPT_CREATE     POST  receivingReceiptRequests
 *   ORACLE_RCV_RECEIPT_LINES_GET  GET   receivingReceiptRequests/{HeaderInterfaceId}/child/lines
 *   ORACLE_RCV_TXN_CREATE         POST  receivingReceiptTransactionRequests
 *   ORACLE_RCV_TXN_GET            GET   receivingReceiptTransactionRequests/{InterfaceTransactionId}
 */
class StoreReceivingService
{
    private const API_RECEIPT_CREATE    = 'ORACLE_RCV_RECEIPT_CREATE';
    private const API_RECEIPT_LINES_GET = 'ORACLE_RCV_RECEIPT_LINES_GET';
    private const API_TXN_CREATE        = 'ORACLE_RCV_TXN_CREATE';
    private const API_TXN_GET           = 'ORACLE_RCV_TXN_GET';

    private const API_ESS_SUBMIT        = 'ORACLE_ESS_SUBMIT';
     private const API_TXN_HISTORY       = 'ORACLE_RCV_TXN_HISTORY';
    private const API_ESS_STATUS        = 'ORACLE_ESS_STATUS';

    /** ESS job ke final status — inke alawa sab "abhi chal raha hai" */
    private const ESS_DONE = ['SUCCEEDED', 'ERROR', 'WARNING', 'CANCELLED', 'EXPIRED', 'FINISHED'];

    public function __construct(private StoreReceiptApiService $api) {}

    private function ctx(int $receiptId, string $operation, ?int $lineId = null): array
    {
        return [
            'process'   => 'STORE_RECEIPT',
            'reference' => "receipt:{$receiptId}" . ($lineId ? ":line:{$lineId}" : ''),
            'operation' => $operation,
        ];
    }

    /* ------------------------------------------------------------------ */

    /** POST par retry NAHI — duplicate receipt ban sakti hai */
    public function postReceipt(int $receiptId, array $payload): array
    {
        $res = $this->api->post(self::API_RECEIPT_CREATE, $payload, [], $this->ctx($receiptId, 'RECEIVE'), StoreReceiptApiService::ADF_ITEM);
        $res->throw();
        return $res->json() ?? [];
    }

    public function postTransaction(int $receiptId, int $lineId, string $step, array $payload): array
    {
        $res = $this->api->post(self::API_TXN_CREATE, $payload, [], $this->ctx($receiptId, $step, $lineId));
        $res->throw();
        return $res->json() ?? [];
    }

    /**
     * RECEIVE ke baad har line ka TransactionId — [DocumentLineNumber => TransactionId]
     * NOTE: pod par field ka naam alag ho to sirf yahi method badlo.
     */
    public function receiveTransactionIds(int $receiptId, int $headerIfaceId, int $expected, int $tries = 12): array
    {
        for ($i = 0; $i < $tries; $i++) {
            sleep($i === 0 ? 3 : 5);

            $res = $this->getPath(self::API_RECEIPT_LINES_GET, ['HeaderInterfaceId' => $headerIfaceId],
                ['onlyData' => 'true', 'limit' => 500], $this->ctx($receiptId, 'RECEIVE_POLL'));
            if (!$res) continue;

            $lines = $res->json('items') ?? [];

            if ($errors = $this->collectErrors($lines)) {
                throw new \RuntimeException('RECEIVE line error: ' . implode(' | ', $errors));
            }

            $map = [];
            foreach ($lines as $ln) {
                if (!empty($ln['TransactionId'])) {
                    $map[(int) $ln['DocumentLineNumber']] = (int) $ln['TransactionId'];
                }
            }
            if (count($map) >= $expected) return $map;
        }

        throw new \RuntimeException("RECEIVE transaction ids not available after {$tries} attempts (HeaderInterfaceId {$headerIfaceId}) — use Retry");
    }

    /** ACCEPT / DELIVER: PENDING → SUCCESS tak poll; InterfaceTransactionId ≠ TransactionId */
    public function waitForTransactionId(int $receiptId, int $lineId, string $step, int $ifaceId, int $tries = 12): int
    {
        for ($i = 0; $i < $tries; $i++) {
            sleep($i === 0 ? 2 : 4);

            $res = $this->getPath(self::API_TXN_GET, ['InterfaceTransactionId' => $ifaceId],
                ['expand' => 'processingErrors'], $this->ctx($receiptId, "{$step}_POLL", $lineId));
            if (!$res) continue;

            $row    = $res->json() ?? [];
            $errors = $this->collectErrors($row);

            if ($errors || ($row['ProcessingStatusCode'] ?? '') === 'ERROR') {
                throw new \RuntimeException("{$step} failed: " . (implode(' | ', $errors) ?: 'ProcessingStatusCode=ERROR'));
            }
            if (!empty($row['TransactionId'])) {
                return (int) $row['TransactionId'];
            }
        }

        throw new \RuntimeException("{$step} is still pending in Oracle (InterfaceTransactionId {$ifaceId}) — use Retry");
    }
        /* ------------------------------------------------------------------ */
    /*  Processed transactions (ESS ke baad) — receivingTransactionsHistory */
    /* ------------------------------------------------------------------ */

    /**
     * Shipment ki saari processed receiving transactions (RECEIVE / ACCEPT / REJECT / DELIVER).
     * Har row: TransactionId, TransactionTypeCode, ParentTransactionId, ShipmentLineId, LineNumber, Quantity, ReceiptNumber …
     */
    public function transactionHistory(int $receiptId, string $shipmentNumber, int $organizationId, string $step): array
    {
        $all    = [];
        $offset = 0;
        $page   = 0;

        do {
            $res = $this->api->get(self::API_TXN_HISTORY, [
                'q'        => "ShipmentNumber={$shipmentNumber}",
                'onlyData' => 'true',
                'limit'    => 500,
                'offset'   => $offset,
            ], [], $this->ctx($receiptId, "{$step}_TXN_HISTORY"));
            $res->throw();

            $all     = array_merge($all, $res->json('items') ?? []);
            $offset += 500;
            $page++;
        } while ($res->json('hasMore') && $page < 10);

        // Same shipment number doosri org me bhi ho sakta hai
        return array_values(array_filter($all, fn ($t) => (int) ($t['OrganizationId'] ?? 0) === $organizationId));
    }

    /**
     * ESS ke baad bhi TransactionId na mile to: interface row abhi bhi hai? (success par Oracle row hata deta hai)
     * Returns Oracle error message agar row ERROR me pada hai, warna null.
     */
    public function interfaceError(int $receiptId, int $lineId, string $step, int $ifaceId): ?string
    {
        try {
            $res = $this->api->get(self::API_TXN_GET, ['expand' => 'processingErrors'],
                ['InterfaceTransactionId' => $ifaceId], $this->ctx($receiptId, "{$step}_IFACE_CHECK", $lineId), 0);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            return null;
        }
        if (!$res->successful()) return null;

        $row    = $res->json() ?? [];
        $errors = $this->collectErrors($row);
        if ($errors || ($row['ProcessingStatusCode'] ?? '') === 'ERROR') {
            return implode(' | ', $errors) ?: 'ProcessingStatusCode=ERROR';
        }
        return null;
    }
    /* ------------------------------------------------------------------ */
    /*  ESS: Receiving Transaction Processor                               */
    /* ------------------------------------------------------------------ */

    /**
     * RcvTxnProcessorJob submit — har step (RECEIVE / INSPECT / DELIVER) ke baad.
     * Returns ESS request id.
     */
    public function submitRcvProcessor(int $receiptId, string $step): int
    {
        $res = $this->api->post(self::API_ESS_SUBMIT, [
            'OperationName'  => 'submitESSJobRequest',
            'JobPackageName' => '/oracle/apps/ess/scm/receiving/receiptsInterface/transactions/processor',
            'JobDefName'     => 'RcvTxnProcessorJob',
            'ESSParameters'  => '#NULL',
        ], [], $this->ctx($receiptId, "{$step}_ESS_SUBMIT"));
        $res->throw();

        $reqId = $res->json('ReqstId');
        if (!$reqId || !is_numeric($reqId)) {
            throw new \RuntimeException("ESS job submit did not return a request id: " . mb_substr($res->body(), 0, 500));
        }
        return (int) $reqId;
    }

/**
     * ESS job complete hone tak wait. Returns final status (SUCCEEDED / ERROR / WARNING …),
     * ya 'TIMEOUT' agar $tries me complete nahi hua (job Oracle me chalta rahega).
     *
     * @param callable|null $onPhase fn(string $phase, string $note, ?int $seconds) — UI progress ke liye
     */
    public function waitEssJob(int $receiptId, int $reqId, string $step, int $tries = 20, ?callable $onPhase = null): string
    {
        $status = 'TIMEOUT';
        $onPhase && $onPhase('ESS_RUNNING', "ESS job {$reqId}: submitted", null);

        for ($i = 0; $i < $tries; $i++) {
            sleep($i === 0 ? 3 : 5);

            try {
                $res = $this->api->get(self::API_ESS_STATUS, [
                    'finder'   => "ESSJobStatusRF;requestId={$reqId}",
                    'onlyData' => 'true',
                ], [], $this->ctx($receiptId, "{$step}_ESS_STATUS"), 0);
            } catch (\Illuminate\Http\Client\ConnectionException) {
                continue;
            }
            if (!$res->successful()) continue;

            $s = strtoupper((string) ($res->json('items.0.RequestStatus') ?? ''));
            if (in_array($s, self::ESS_DONE, true)) { $status = $s; break; }
            $onPhase && $onPhase('ESS_RUNNING', "ESS job {$reqId}: " . ($s ?: 'WAITING'), null);
        }

        // Job complete hone ke baad bhi transactions history me aane me time lagta hai →
        // history API se pehle fixed wait (RECEIVE / INSPECT / DELIVER teeno ke liye)
        $settle = (int) config('wms.ess_settle_seconds', 60);
        $onPhase && $onPhase('ESS_SETTLE', "ESS job {$reqId}: {$status} — waiting for Oracle history", $settle);
        sleep($settle);

        return $status;
    }

    /** TransactionId lao — pending ho to null (throw nahi), Oracle processing error ho to throw */
    public function transactionIdOrNull(int $receiptId, int $lineId, string $step, int $ifaceId, int $tries = 3): ?int
    {
        try {
            return $this->waitForTransactionId($receiptId, $lineId, $step, $ifaceId, $tries);
        } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(), 'still pending')) return null;
            throw $e;
        }
    }
    /* ------------------------------------------------------------------ */

    /** Nested response me kahin bhi Oracle error message ho to nikaal lo */
    public function collectErrors(array $data): array
    {
        $out = [];
        array_walk_recursive($data, function ($v, $k) use (&$out) {
            if (is_string($v) && $v !== '' && in_array($k, ['ErrorMessage', 'ErrorMessageText'], true)) {
                $out[] = $v;
            }
        });
        return array_values(array_unique($out));
    }

    /** Poll GET — network glitch par null (polling loop agla try karega), 4xx par exception */
    private function getPath(string $apiCode, array $path, array $query, array $ctx): ?Response
    {
        try {
            $res = $this->api->get($apiCode, $query, $path, $ctx, retries: 0);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            return null;
        }
        if ($res->serverError()) return null;
        $res->throw();
        return $res;
    }
}