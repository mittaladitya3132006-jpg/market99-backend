<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use Throwable;

class BranchMasterSyncService
{
    public function __construct(
        protected ApiConfigService $apiConfigService
    ) {}

    /**
     * MSSQL-safe current datetime string.
     */
    private function nowStr(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    public function sync(?string $branchCode = null): array
    {
        $apiCode = 'BRANCH_MASTER_SYNC';
        $logId   = null;
        $nowStr  = $this->nowStr();

        try {

            /*
            ===================================
            CREATE SYNC LOG ENTRY (START)
            ===================================
            */

            $logId = DB::table('sync_logs')->insertGetId([
                'sync_type'  => $apiCode,
                'started_at' => $nowStr,
                'created_at' => $nowStr,
            ]);

            $totalSaved = 0;

            /*
            ===================================
            API CALL
            ===================================
            */

            $runtimeBody = [];

            if (!empty($branchCode)) {
                $runtimeBody['branch_code'] = $branchCode;
            }

            $apiResult = $this->apiConfigService->call(
                $apiCode,
                $runtimeBody
            );

            $rows = $this->extractRowsFromApiResult($apiResult);

            if (!empty($rows)) {
                $this->upsertBatch($rows);
                $totalSaved = count($rows);
            }

            /*
            ===================================
            UPDATE SYNC LOG (SUCCESS)
            ===================================
            */

            DB::table('sync_logs')
                ->where('id', $logId)
                ->update([
                    'total_rows'  => $totalSaved,
                    'success'     => 1,
                    'message'     => 'Branch master synced successfully',
                    'finished_at' => $this->nowStr(),
                    'updated_at'  => $this->nowStr(),
                ]);

            Log::info('Branch master sync completed', [
                'total_saved' => $totalSaved
            ]);

            return [
                'success'     => true,
                'message'     => 'Branch master synced successfully',
                'total_saved' => $totalSaved,
                'status_code' => 200
            ];

        } catch (Throwable $e) {

            /*
            ===================================
            UPDATE SYNC LOG (FAILED)
            ===================================
            */

            if ($logId) {
                DB::table('sync_logs')
                    ->where('id', $logId)
                    ->update([
                        'success'     => 0,
                        'message'     => $e->getMessage(),
                        'finished_at' => $this->nowStr(),
                        'updated_at'  => $this->nowStr(),
                    ]);
            }

            Log::error('Branch master sync error', [
                'message' => $e->getMessage(),
                'line'    => $e->getLine(),
                'file'    => $e->getFile()
            ]);

            return [
                'success'     => false,
                'message'     => $e->getMessage(),
                'status_code' => 500
            ];
        }
    }


    private function extractRowsFromApiResult(array $apiResult): array
    {
        if (!($apiResult['success'] ?? false)) {
            throw new \RuntimeException($apiResult['message'] ?? 'Remote API failed');
        }

        $json = $apiResult['response'] ?? null;

        if (!isset($json['success']) || $json['success'] !== true) {
            throw new \RuntimeException($json['message'] ?? 'Remote API unsuccessful');
        }

        if (!isset($json['data']) || !is_array($json['data'])) {
            throw new \RuntimeException('Invalid API data');
        }

        return $json['data'];
    }


    /*
    ===================================
    UPSERT BRANCHES
    ===================================
    */

    private function upsertBatch(array $rows): void
    {
        $insertData = [];
        $nowStr     = $this->nowStr(); // MSSQL-safe datetime string

        foreach ($rows as $row) {

            $insertData[] = [
                'state'               => $this->nullableString($row['state'] ?? null),
                'gst_state_code'      => $this->nullableString($row['gstStateCode'] ?? null),
                'store_grade'         => $this->nullableString($row['storeGrade'] ?? null),
                'branch_code'         => $this->toInt($row['branchCode'] ?? null),
                'Fin_Act_Code'         => $this->toInt($row['Fin_Act_Code'] ?? null),
                'branch_name'         => $this->toString($row['branchName'] ?? ''),
                'branch_phone_number' => $this->nullableString($row['branch_Phone_Number'] ?? null),
                'accnt_name'          => $this->nullableString($row['accntName'] ?? null),
                'accnt_user_code'     => $this->nullableString($row['accntUserCode'] ?? null),
                'wh_store_code'       => $this->nullableString($row['wh_store_code'] ?? null),
                'short_name'          => $this->nullableString($row['shortName'] ?? null),
                'tax_region'          => $this->nullableString($row['taxRegion'] ?? null),
                'gst_number'          => $this->nullableString($row['Gst_Number'] ?? null),
                'gst_date'            => $this->normalizeDate($row['Gst_date'] ?? null),
                'city'                => $this->nullableString($row['city'] ?? null),
                'pin_code'            => $this->nullableString($row['pinCode'] ?? null),
                'address'             => $this->nullableString($row['Address'] ?? null),
                'opn_date'            => $this->normalizeDate($row['opnDate'] ?? null),
                'cls_date'            => $this->normalizeDate($row['clsDate'] ?? null),
                'mobile_no'           => $this->nullableString($row['branch_Phone_Number'] ?? null),
                'is_active'           => 1, // BIT-safe
                'created_at'          => $nowStr,
                'updated_at'          => $nowStr,
            ];
        }

        foreach (array_chunk($insertData, 50) as $chunk) {

            DB::table('branches')->upsert(
                $chunk,
                ['branch_code'], // unique key
                [
                    'state',
                    'gst_state_code',
                    'store_grade',
                    'Fin_Act_Code',
                    'branch_name',
                    'branch_phone_number',
                    'accnt_name',
                    'accnt_user_code',
                    'wh_store_code',
                    'short_name',
                    'tax_region',
                    'gst_number',
                    'gst_date',
                    'city',
                    'pin_code',
                    'address',
                    'opn_date',
                    'cls_date',
                    'mobile_no',
                    'is_active',
                    'updated_at'
                ]
            );
        }
    }


    private function normalizeDate($value): ?string
    {
        if (empty($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (Throwable $e) {
            return null;
        }
    }

    private function toString($value, string $default = ''): string
    {
        if ($value === null) {
            return $default;
        }

        return trim((string) $value);
    }

    private function nullableString($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function toInt($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (int)$value : null;
    }
}