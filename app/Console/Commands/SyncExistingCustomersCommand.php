<?php

namespace App\Console\Commands;

use App\Services\OracleCustomerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SyncExistingCustomersCommand extends Command
{
    protected $signature = 'oracle:sync-all-customers {--limit=100 : Maximum number of customers to process} {--gst= : Filter by a specific GSTIN}';

    protected $description = 'Bulk sync GST customers (with multiple addresses/sites) from mst_gst_lookup to Oracle Cloud';

    public function handle(OracleCustomerService $customerService): int
    {
        $this->info("==============================================================================");
        $this->info(" Bulk Customer Sync: Reading from mst_gst_lookup & mst_gst_lookup_addresses ");
        $this->info("==============================================================================");

        $limit     = (int) $this->option('limit');
        $filterGst = $this->option('gst');

        $this->comment("Fetching GST customer records from MSSQL [cpdb].[dbo].[mst_gst_lookup]...");

        try {
            $query = DB::connection('sqlsrv')
                ->table('mst_gst_lookup as g')
                ->leftJoin('mst_gst_lookup_addresses as a', 'g.id', '=', 'a.gst_lookup_id')
                ->whereNotNull('g.gstin')
                ->where('g.gstin', '!=', '');

            if ($filterGst) {
                $query->where('g.gstin', $filterGst);
            }

            $rows = $query->select([
                'g.id as lookup_id',
                'g.gstin',
                'g.pan',
                'g.legal_name',
                'g.trade_name',
                'g.state_code',
                'g.state_name',
                'g.state_alpha_code',
                'a.id as address_id',
                'a.address_type',
                'a.addr',
                'a.addr1',
                'a.addr2',
                'a.building_number',
                'a.building_name',
                'a.street',
                'a.locality',
                'a.city',
                'a.district',
                'a.pincode',
                'a.pinc',
                'a.state_in_address'
            ])
            ->orderBy('g.id', 'asc')
            ->get();

        } catch (\Throwable $e) {
            $this->error("Error querying MSSQL mst_gst_lookup tables: " . $e->getMessage());
            return 1;
        }

        if ($rows->isEmpty()) {
            $this->warn("No GST records found in mst_gst_lookup table.");
            return 0;
        }

        // Same GST ke saare address rows ek saath group karo — ek GST = ek customer, multiple sites
        $customers = $rows->groupBy('lookup_id');

        // --limit yahan customer-count pe apply hoga, address-row count pe nahi
        if ($limit > 0) {
            $customers = $customers->take($limit);
        }

        $total = $customers->count();
        $this->info("Found {$total} unique customer(s) (with " . $rows->count() . " total address record(s)).\n");

        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $successCount = 0;
        $existedCount = 0;
        $failedCount  = 0;
        $siteAddedCount = 0;
        $summaryTable = [];

        foreach ($customers as $lookupId => $addressRows) {
            $cust      = $addressRows->first(); // GST-level fields (gstin, legal_name, state) sabme same hain
            $gstNumber = trim($cust->gstin);     // FIX: was referenced everywhere below but never defined
            $panNumber = trim($cust->pan);

            // UPDATED: trade_name is now the primary source for organization_name,
            // falling back to legal_name, then a generic placeholder — previously
            // legal_name took priority.
            $orgName = !empty($cust->trade_name) ? trim($cust->trade_name) : (!empty($cust->legal_name) ? trim($cust->legal_name) : 'COMPANY ' . $gstNumber);
            $state   = !empty($cust->state_name) ? trim($cust->state_name) : (!empty($cust->state_in_address) ? trim($cust->state_in_address) : 'Karnataka');

            $partyNumber = '3' . str_pad((string) $lookupId, 4, '0', STR_PAD_LEFT);

            // Pehla address row = Primary/BILL_TO (Party creation ke saath jayega)
            $primaryAddr = $addressRows->first();
            // Baaki addresses = additional sites (agar hain to)
            $extraAddrs  = $addressRows->count() > 1 ? $addressRows->slice(1) : collect();

            $primaryAddress1 = !empty($primaryAddr->addr1) ? trim($primaryAddr->addr1) : (!empty($primaryAddr->addr) ? trim($primaryAddr->addr) : 'NO 26 16TH CROSS LAKKASANDRA');
            $primaryAddress2 = !empty($primaryAddr->addr2) ? trim($primaryAddr->addr2) : (!empty($primaryAddr->locality) ? trim($primaryAddr->locality) : ($primaryAddr->street ?? ''));
            $primaryCity     = !empty($primaryAddr->city) ? trim($primaryAddr->city) : (!empty($primaryAddr->district) ? trim($primaryAddr->district) : 'Bengaluru');
            $primaryPincode  = !empty($primaryAddr->pincode) ? trim($primaryAddr->pincode) : (!empty($primaryAddr->pinc) ? trim($primaryAddr->pinc) : '560030');

            $customerPayload = [
                'taxpayer_id'       => $panNumber,
                'party_number'      => $partyNumber,
                'organization_name' => mb_substr($orgName, 0, 240),
                'address1'          => mb_substr($primaryAddress1, 0, 240),
                'address2'          => mb_substr($primaryAddress2, 0, 240),
                'city'              => $primaryCity,
                'state'             => $state,
                'postal_code'       => $primaryPincode,
                'country'           => 'IN',
            ];

            try {
                $result = $customerService->syncCustomer($customerPayload);

                if ($result['already_exists']) {
                    $existedCount++;
                    $status = 'ALREADY EXISTS';
                } else {
                    $successCount++;
                    $status = 'CREATED';
                    $this->saveToLocalTables($result, $customerPayload);
                }

                // Baaki addresses ko additional sites ke roop me add karo (Account Site + Reference Accounts ke saath)
                $addedSitesForThisCustomer = 0;
                if (!empty($result['party_id']) && !empty($result['customer_account_id']) && $extraAddrs->count() > 0) {
                    foreach ($extraAddrs as $addr) {
                        try {
                            $addr1 = !empty($addr->addr1) ? trim($addr->addr1) : trim($addr->addr ?? '');
                            $addr2 = !empty($addr->addr2) ? trim($addr->addr2) : trim($addr->locality ?? ($addr->street ?? ''));
                            $city  = !empty($addr->city) ? trim($addr->city) : trim($addr->district ?? '');
                            $pin   = !empty($addr->pincode) ? trim($addr->pincode) : trim($addr->pinc ?? '');

                            $customerService->addAdditionalPartySite(
                                $partyNumber,
                                $result['party_id'],
                                $result['customer_account_id'],
                                $partyNumber,
                                [
                                    'address1'    => mb_substr($addr1, 0, 240),
                                    'address2'    => mb_substr($addr2, 0, 240),
                                    'city'        => $city ?: $primaryCity,
                                    'state'       => $state,
                                    'postal_code' => $pin ?: $primaryPincode,
                                    'country'     => 'IN',
                                    'site_name'   => $city ?: 'Branch',
                                ]
                            );

                            $addedSitesForThisCustomer++;
                            $siteAddedCount++;
                        } catch (\Throwable $e) {
                            Log::warning("Additional site add failed for {$gstNumber}: " . $e->getMessage());
                        }
                    }
                }

                $statusWithSites = $status . ($addedSitesForThisCustomer > 0 ? " (+{$addedSitesForThisCustomer} sites)" : '');

                $summaryTable[] = [
                    $gstNumber,
                    mb_substr($orgName, 0, 25),
                    $result['party_number'] ?? 'N/A',
                    $result['party_id'] ?? 'N/A',
                    $statusWithSites
                ];
            } catch (\Throwable $e) {
                $failedCount++;
                Log::error("Failed to bulk sync GST Customer [{$gstNumber}]: " . $e->getMessage());
                $summaryTable[] = [
                    $gstNumber,
                    mb_substr($orgName, 0, 25),
                    'N/A',
                    'N/A',
                    'FAILED: ' . mb_substr($e->getMessage(), 0, 80)
                ];
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $this->info("==========================================================================");
        $this->info(" Bulk Customer Sync Completed ");
        $this->info("==========================================================================");
        $this->line("- Total Unique Customers Processed : {$total}");
        $this->line("- Newly Created in Oracle          : {$successCount}");
        $this->line("- Already Existed                  : {$existedCount}");
        $this->line("- Additional Sites Added           : {$siteAddedCount}");
        $this->line("- Failed                            : {$failedCount}");
        $this->newLine();

        $this->table(['GSTIN', 'Legal / Trade Name', 'Party / Acc No', 'Oracle PartyId', 'Status'], $summaryTable);

        return 0;
    }

    /**
     * Helper to save created Oracle records into local database tables (oracle_parties, oracle_accounts)
     */
    protected function saveToLocalTables(array $result, array $payload): void
    {
        try {
            DB::connection('sqlsrv')->table('oracle_parties')->updateOrInsert(
                ['taxpayer_id' => $payload['taxpayer_id']],
                [
                    'party_id'          => $result['party_id'] ?? null,
                    'party_number'      => $result['party_number'] ?? null,
                    'organization_name' => $payload['organization_name'],
                    'updated_at'        => now(),
                ]
            );

            if (!empty($result['customer_account_id'])) {
                DB::connection('sqlsrv')->table('oracle_accounts')->updateOrInsert(
                    ['account_number' => $result['party_number']],
                    [
                        'party_id'            => $result['party_id'],
                        'customer_account_id' => $result['customer_account_id'],
                        'account_name'        => $payload['organization_name'],
                        'updated_at'          => now(),
                    ]
                );
            }
        } catch (\Throwable $e) {
            Log::warning("Could not write to local oracle_parties table: " . $e->getMessage());
        }
    }
}