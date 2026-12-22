<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RegOfferSyncService
{
    // MSSQL has 2100-parameter limit. m99_reg_offer insert has ~14 columns.
    // 150 rows × 12 cols = 1800 params (safe margin).
    const INSERT_CHUNK = 100;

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

    public function sync(?string $itmCode = null): array
    {
        $apiCode = 'REG_OFFER_SYNC';
        $logId   = null;

        try {

            /*
            ===================================
            CREATE SYNC LOG ENTRY (START)
            ===================================
            */

            $logId = DB::table('sync_logs')->insertGetId([
                'sync_type'  => $apiCode,
                'started_at' => $this->nowStr(),
                'created_at' => $this->nowStr(),
            ]);

            $runtimeBody = [];

            if (!empty($itmCode)) {
                $runtimeBody['itm_code'] = (string) $itmCode;
            }

            $apiResult = $this->apiConfigService->call($apiCode, $runtimeBody);

            if (!($apiResult['success'] ?? false)) {

                DB::table('sync_logs')
                    ->where('id', $logId)
                    ->update([
                        'success'     => 0,
                        'message'     => $apiResult['message'] ?? 'API request failed',
                        'finished_at' => $this->nowStr(),
                        'updated_at'  => $this->nowStr(),
                    ]);

                Log::error('Reg offer sync failed: API call failed', [
                    'api_result' => $apiResult,
                ]);

                return [
                    'success'     => false,
                    'message'     => $apiResult['message'] ?? 'Remote API request failed.',
                    'status_code' => 500,
                ];
            }

            $json = $apiResult['response'] ?? null;

            if (!is_array($json)) {
                throw new \RuntimeException('Invalid response format received from remote API.');
            }

            if (!isset($json['success']) || $json['success'] !== true) {
                throw new \RuntimeException($json['message'] ?? 'Remote API returned unsuccessful response.');
            }

            $rows = $json['data'] ?? [];

            if (!is_array($rows)) {
                throw new \RuntimeException('Remote API data is invalid.');
            }

            DB::beginTransaction();

            /*
            ===================================
            FULL SNAPSHOT DELETE
            ===================================
            */

            DB::table('m99_reg_offer')->delete();

            if (!empty($rows)) {

                $insertData = [];
                $nowStr     = $this->nowStr(); // MSSQL-safe datetime string

                foreach ($rows as $row) {

                    $insertData[] = [
                        'schm_type'     => $row['schm_type']     ?? null,
                        'schm_camp_nm'  => $row['schm_camp_nm']  ?? null,
                        'schm_camp_grp' => $row['schm_camp_grp'] ?? null,
                        'group_name'    => $row['group_name']    ?? null,
                        'itm_code'      => $row['itm_code']      ?? null,
                        'start_date'    => $this->normalizeDate($row['start_date'] ?? null),
                        'start_day'     => $row['start_day']     ?? null,
                        'end_date'      => $this->normalizeDate($row['end_date'] ?? null),
                        'end_day'       => $row['end_day']       ?? null,
                        'regStatus'     => $row['regStatus']     ?? null,
                        'branch_code'   => $row['branch_code']     ?? null,
                        'offerType'     => $row['offerType']     ?? null,
                        'created_at'    => !empty($row['createdOn']) ? $this->normalizeDateTime($row['createdOn']) : $nowStr,
                        'updated_at'    => !empty($row['updatedOn']) ? $this->normalizeDateTime($row['updatedOn']) : $nowStr,
                    ];
                }

                // MSSQL: chunk size limited by 2100-parameter cap (see INSERT_CHUNK)
                foreach (array_chunk($insertData, self::INSERT_CHUNK) as $chunk) {
                    DB::table('m99_reg_offer')->insert($chunk);
                }
            }

            DB::commit();

            /*
            ===================================
            UPDATE SYNC LOG (SUCCESS)
            ===================================
            */

            DB::table('sync_logs')
                ->where('id', $logId)
                ->update([
                    'total_rows'  => count($rows),
                    'success'     => 1,
                    'message'     => 'Reg offer synced successfully',
                    'finished_at' => $this->nowStr(),
                    'updated_at'  => $this->nowStr(),
                ]);

            Log::info('Reg offer sync completed successfully', [
                'total_received' => count($rows),
                'itm_code'       => $itmCode,
            ]);

            return [
                'success'        => true,
                'message'        => 'Reg offer synced successfully.',
                'total_received' => count($rows),
                'total_saved'    => count($rows),
                'status_code'    => 200,
            ];

        } catch (Throwable $e) {

            DB::rollBack();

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

            Log::error('Reg offer sync exception', [
                'message' => $e->getMessage(),
                'line'    => $e->getLine(),
                'file'    => $e->getFile(),
            ]);

            return [
                'success'     => false,
                'message'     => $e->getMessage(),
                'status_code' => 500,
            ];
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

    private function normalizeDateTime($value): ?string
    {
        if (empty($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (Throwable $e) {
            return null;
        }
    }
}