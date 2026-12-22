<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ItemOrgAssociationCommand extends Command
{
    /**
     * Reads items from Oracle_Item and orgs from Oracle_Inv_Org,
     * then pushes every item to every org in Oracle Fusion.
     *
     * Usage:
     *   php artisan oracle:item-org
     *   php artisan oracle:item-org --org=WHM99
     */
    protected $signature = 'oracle:item-org {--org= : Restrict the run to a single organization code}';

    protected $description = 'Associate items with orgs in Oracle Fusion and log the result';

    protected const API_URL = 'https://m99-iaeqiz-test.fa.ocs.oraclecloud.com/fscmRestApi/resources/11.13.18.05/itemsV2';

    protected const ORACLE_USERNAME = 'test.user';

    protected const ORACLE_PASSWORD = 'Welcome@123';

    protected const SLEEP_SECONDS = 0;

    public function handle(): int
    {
        $items = DB::table('Oracle_Item')->pluck('item_code')->filter()->unique()->values();
        $orgs  = DB::table('Oracle_Inv_Org')->pluck('Inv_Org')->filter()->unique()->values();

        if ($onlyOrg = $this->option('org')) {
            $orgs = $orgs->filter(fn ($o) => $o === $onlyOrg)->values();
        }

        if ($items->isEmpty() || $orgs->isEmpty()) {
            $this->error('No items or no orgs found.');
            return self::FAILURE;
        }

        $this->info("Items: {$items->count()} | Orgs: {$orgs->count()} | Total pairs: " . ($items->count() * $orgs->count()));

        $success = 0;
        $failed  = 0;
        $skipped = 0;

        foreach ($orgs as $orgCode) {
            $this->line("-- Org: {$orgCode} --");

            foreach ($items as $itemCode) {

                $alreadyDone = DB::table('item_org_association')
                    ->where('item_code', $itemCode)
                    ->where('organization_code', $orgCode)
                    ->where('status', 'success')
                    ->exists();

                if ($alreadyDone) {
                    $skipped++;
                    continue;
                }

                if ($this->pushOne($itemCode, $orgCode)) {
                    $success++;
                    $this->line("  ? {$orgCode} - {$itemCode}");
                } else {
                    $failed++;
                    $this->error("  ? {$orgCode} - {$itemCode}");
                }

                sleep(self::SLEEP_SECONDS);
            }
        }

        $this->info("Done. Success: {$success}, Failed: {$failed}, Skipped: {$skipped}");

        return self::SUCCESS;
    }

    protected function pushOne(string $itemCode, string $orgCode): bool
    {
        try {
            $response = Http::withBasicAuth(self::ORACLE_USERNAME, self::ORACLE_PASSWORD)
                ->acceptJson()
                ->timeout(60)
                ->post(self::API_URL, [
                    'ItemNumber'       => $itemCode,
                    'OrganizationCode' => $orgCode,
                ]);

            $this->logResult(
                $itemCode,
                $orgCode,
                $response->successful() ? 'success' : 'failed',
                $response->successful() ? null : $response->body()
            );

            return $response->successful();

        } catch (\Throwable $e) {
            Log::error('Item-Org push failed', ['item_code' => $itemCode, 'org' => $orgCode, 'message' => $e->getMessage()]);
            $this->logResult($itemCode, $orgCode, 'failed', $e->getMessage());
            return false;
        }
    }

    protected function logResult(string $itemCode, string $orgCode, string $status, ?string $error): void
    {
        DB::table('item_org_association')->updateOrInsert(
            ['item_code' => $itemCode, 'organization_code' => $orgCode],
            [
                'status'          => $status,
                'error_message'   => $error,
                'pushed_at'       => $status === 'success' ? now() : null,
                'last_attempt_at' => now(),
            ]
        );
    }
}