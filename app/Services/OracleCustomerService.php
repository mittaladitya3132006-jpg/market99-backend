<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OracleCustomerService
{
    // sl_head20262027.erp_bill_status (tinyint) — confirmed mapping
    protected const ERP_BILL_STATUS_PENDING          = 0;
    protected const ERP_BILL_STATUS_SUCCESS          = 1;
    protected const ERP_BILL_STATUS_FAILED_RETRYABLE = 2;
    protected const ERP_BILL_STATUS_FAILED           = 3;

    // sl_head20262027.oracle_sync_status (tinyint) — confirmed mapping
    protected const ORACLE_SYNC_STATUS_PENDING = 0;
    protected const ORACLE_SYNC_STATUS_SUCCESS = 1;
    protected const ORACLE_SYNC_STATUS_FAILED  = 2;
    protected const TARGET_SUBINVENTORY_CODE = 'Main-Salea';
    public function __construct(protected OracleApiConfigService $api) {}

    /**
     * Flow:
     * 1. Save in oracle_parties first (party_id NULL — only this table allows nullable)
     * 2. Oracle Party create (REST) → get party_id → update oracle_parties
     * 3. Now party_id is known → create rows in oracle_accounts and oracle_party_sites
     * 4. Oracle Account create (SOAP) → update oracle_accounts (customer_account_id)
     * 5. Oracle Site/Address lookup (REST) → update oracle_party_sites (site details)
     * 6. Oracle mergeCustomerAccount (SOAP) — create BILL_TO Customer Account Site
     *    (MANDATORY — Reference Accounts fail without this, confirmed via AR-857304 error)
     *    NOTE (24-Aug-2026): Bill To and Ship To now resolve to the SAME location —
     *    no separate/unique ShipTo location is generated anymore (see createBillToAccountSite).
     * 7. Oracle Reference Accounts create (SOAP) → final update to oracle_account_sites
     * 8. Oracle Party Site Tax Profile create (REST) → get PartyTaxProfileId
     * 9. Oracle Tax Registration create (SOAP/REST) — GSTIN (if supplied) and PAN
     *
     * NOTE (24-Aug-2026): $payload['taxpayer_id'] now carries the customer's PAN number
     * instead of GSTIN. It still maps to Oracle's TaxpayerIdentificationNumber field and
     * the oracle_parties.taxpayer_id column — only the VALUE the caller passes has changed
     * (GST → PAN), the key/column name is unchanged. Make sure whoever builds $payload
     * upstream is now sourcing PAN, not GSTIN.
     *
     * NOTE (added with Tax Profile support): GSTIN is NOT expected in $payload —
     * it's looked up in saveParty() from cpdb.dbo.mst_gst_lookup by PAN
     * ($payload['taxpayer_id']) and saved to oracle_parties.gstin. If found, it's
     * also used to create a GSTIN tax registration alongside the PAN registration.
     */
    public function syncCustomer(array $payload): array
    {
        // STEP 0: Save in oracle_parties first (also resolves + saves GSTIN from mst_gst_lookup by PAN)
        $partyRow = $this->saveParty($payload);

        try {
            // Already-exists check — PAN first, PartyNumber second (catches pre-PAN-switch parties)
            $existing = $this->findExistingParty($payload['taxpayer_id'], $payload['party_number'] ?? null);
            if ($existing) {
                DB::connection('sqlsrv')->table('oracle_parties')
                    ->where('party_number', $payload['party_number'])
                    ->update(['party_id' => $existing['party_id'], 'status' => 'ACTIVE', 'updated_at' => now()]);

                $this->saveAccount($payload, $existing['party_id']);
                $this->savePartySite($payload, $existing['party_id']);

                // Fetch existing account's customer_account_id from central DB
                $existingAccount = DB::connection('sqlsrv')->table('oracle_accounts')
                    ->where('account_number', $existing['party_number'])
                    ->first();

                // Party Site Tax Profile + Registrations — for EVERY site this party
                // has in oracle_party_sites, skipping ones that already have a profile.
                // Isolated in its own try/catch: a tax-profile failure should NOT mark
                // the whole customer sync as FAILED when party/account/site already
                // succeeded — it just gets logged and can be retried separately.
                $taxProfilesBySite = [];
                try {
                    $taxProfilesBySite = $this->syncAllPartyTaxProfiles(
                        $existing['party_id'],
                        $existing['party_number'],
                        $partyRow['gstin'] ?? null,
                        $payload['taxpayer_id'] ?? null
                    );
                } catch (\Throwable $taxException) {
                    Log::error("syncAllPartyTaxProfiles failed for existing party [{$existing['party_number']}]: " . $taxException->getMessage());
                }

                return [
                    'already_exists'      => true,
                    'party_id'            => $existing['party_id'],
                    'party_number'        => $existing['party_number'],
                    'customer_account_id' => $existingAccount->customer_account_id ?? null,
                    'tax_profiles'        => $taxProfilesBySite, // site_number => party_tax_profile_id, for ALL sites
                ];
            }

            // STEP 1: Party Creation (REST) → get party_id
            $party = $this->createParty($payload);
            DB::connection('sqlsrv')->table('oracle_parties')
                ->where('party_number', $payload['party_number'])
                ->update([
                    'party_id'   => $party['party_id'],
                    'status'     => 'ACTIVE',
                    'updated_at' => now(),
                ]);

            // Now party_id is known — so these two tables can be populated
            $this->saveAccount($payload, $party['party_id']);
            $this->savePartySite($payload, $party['party_id']);

            // STEP 2: Customer Account Creation (SOAP) → update oracle_accounts
            $account = $this->createCustomerAccount($party['party_id'], $party['party_number'], $payload['organization_name']);
            DB::connection('sqlsrv')->table('oracle_accounts')
                ->where('account_number', $party['party_number'])
                ->update([
                    'customer_account_id' => $account['customer_account_id'],
                    'updated_at'          => now(),
                ]);

            // STEP 3: Site/Address lookup (REST) → update oracle_party_sites
            $site = $this->getPartySite($party['party_number']);
            DB::connection('sqlsrv')->table('oracle_party_sites')
                ->where('party_number', $party['party_number'])
                ->update([
                    'party_site_id' => $site['party_site_id'],
                    'location_id'   => $site['location_id'],
                    'site_number'   => $site['site_number'],
                    'updated_at'    => now(),
                ]);

            // STEP 4: mergeCustomerAccount — create BILL_TO Customer Account Site
            // (MANDATORY — Reference Accounts fail without this: AR-857304)
            $accountSite = $this->createBillToAccountSite(
                $account['customer_account_id'],
                $party['party_id'],
                $site['party_site_id'],
                $party['party_number'],
                $site['site_number']   // Bill To and Ship To now share the same Location (site_number, same value saved to oracle_party_sites)
            );

            DB::connection('sqlsrv')->table('oracle_account_sites')->updateOrInsert(
                ['customer_account_id' => $account['customer_account_id']],
                [
                    'customer_account_site_id' => $accountSite['customer_account_site_id'],
                    'party_site_id'            => $site['party_site_id'],
                    'set_id'                   => $accountSite['set_id'],
                    'set_code'                 => 'M99_IND_BU',
                    'bill_to_site_use_id'      => $accountSite['bill_to_site_use_id'],
                    'ship_to_site_use_id'      => $accountSite['ship_to_site_use_id'],
                    'is_mapped'                => 1,
                    'updated_at'               => now(),
                ]
            );

            // STEP 5: Reference Accounts (SOAP) — Account Site now exists
            $this->createReferenceAccounts($party['party_number'], $account['account_number'], $site['site_number']);

            DB::connection('sqlsrv')->table('oracle_account_sites')
                ->where('customer_account_id', $account['customer_account_id'])
                ->update(['reference_accounts_created' => 1, 'updated_at' => now()]);

            // STEP 6: Party Site Tax Profile + Registrations (GSTIN / PAN) — for EVERY
            // site this party has in oracle_party_sites (which, by now, already
            // includes the site_number update from STEP 3 above), skipping sites
            // that already have a profile. GSTIN comes from $partyRow (resolved from
            // mst_gst_lookup by PAN in saveParty()). $payload['taxpayer_id'] is PAN
            // (per the 24-Aug-2026 switch noted above).
            //
            // Isolated in its own try/catch: a tax-profile failure should NOT mark
            // the whole customer sync as FAILED — party/account/site/reference-accounts
            // already succeeded by this point. The failure is logged so it can be
            // investigated/retried separately (e.g. via syncAllPartyTaxProfiles()).
            $taxProfilesBySite = [];
            try {
                $taxProfilesBySite = $this->syncAllPartyTaxProfiles(
                    $party['party_id'],
                    $party['party_number'],
                    $partyRow['gstin'] ?? null,
                    $payload['taxpayer_id'] ?? null
                );
            } catch (\Throwable $taxException) {
                Log::error("syncAllPartyTaxProfiles failed for new party [{$party['party_number']}]: " . $taxException->getMessage());
            }

            return [
                'already_exists'       => false,
                'party_id'             => $party['party_id'],
                'party_number'         => $party['party_number'],
                'customer_account_id'  => $account['customer_account_id'],
                'party_tax_profile_id' => $taxProfilesBySite[$site['site_number']] ?? null,
                'tax_profiles'         => $taxProfilesBySite, // site_number => party_tax_profile_id, for ALL sites
            ];

        } catch (\Throwable $e) {
            DB::connection('sqlsrv')->table('oracle_parties')
                ->where('party_number', $payload['party_number'])
                ->update(['status' => 'FAILED', 'updated_at' => now()]);

            Log::error("OracleCustomerService::syncCustomer failed [{$payload['taxpayer_id']}]: " . $e->getMessage());
            throw $e;
        }
    }
/**
 * Ensures a customer exists in Oracle for a given GSTIN — looks it up from
 * mst_gst_lookup (+ addresses), builds the same payload SyncExistingCustomersCommand
 * builds, and calls syncCustomer(). Idempotent: if the party already exists in
 * Oracle, syncCustomer() skips the creation steps internally (already_exists=true)
 * and this just returns fast — so it's SAFE and CHEAP to call this before every
 * B2B bill push, even for a customer synced a thousand times before.
 *
 * @param string $gstin
 * @return array|null  syncCustomer()'s result array, or null if no mst_gst_lookup row exists for this GSTIN
 */
public function ensureCustomerFromGstin(string $gstin): ?array
{
    $gstin = trim($gstin);

    $cust = DB::table('mst_gst_lookup')
        ->where('gstin', $gstin)
        ->first();

    if (!$cust) {
        return null;
    }

    $addressRows = DB::table('mst_gst_lookup_addresses')
        ->where('gst_lookup_id', $cust->id)
        ->get();

    $panNumber = trim($cust->pan);
    $orgName   = !empty($cust->trade_name) ? trim($cust->trade_name) : (!empty($cust->legal_name) ? trim($cust->legal_name) : 'COMPANY ' . $gstin);
    $state     = !empty($cust->state_name) ? trim($cust->state_name) : 'Karnataka';
    $partyNumber = '3' . str_pad((string) $cust->id, 4, '0', STR_PAD_LEFT);

    $primaryAddr = $addressRows->first();
    $extraAddrs  = $addressRows->count() > 1 ? $addressRows->slice(1) : collect();

    $primaryAddress1 = !empty($primaryAddr->addr1 ?? null) ? trim($primaryAddr->addr1) : (!empty($primaryAddr->addr ?? null) ? trim($primaryAddr->addr) : 'NO 26 16TH CROSS LAKKASANDRA');
    $primaryAddress2 = !empty($primaryAddr->addr2 ?? null) ? trim($primaryAddr->addr2) : (!empty($primaryAddr->locality ?? null) ? trim($primaryAddr->locality) : ($primaryAddr->street ?? ''));
    $primaryCity     = !empty($primaryAddr->city ?? null) ? trim($primaryAddr->city) : (!empty($primaryAddr->district ?? null) ? trim($primaryAddr->district) : 'Bengaluru');
    $primaryPincode  = !empty($primaryAddr->pincode ?? null) ? trim($primaryAddr->pincode) : (!empty($primaryAddr->pinc ?? null) ? trim($primaryAddr->pinc) : '560030');

    $payload = [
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

    $result = $this->syncCustomer($payload);

    // Same additional-sites logic as the bulk command — only runs for a
    // brand-new party (already_exists parties keep their sites as-is here;
    // syncCustomer() itself already re-syncs tax profiles for existing sites).
    if (!$result['already_exists'] && !empty($result['party_id']) && !empty($result['customer_account_id']) && $extraAddrs->count() > 0) {
        foreach ($extraAddrs as $addr) {
            try {
                $addr1 = !empty($addr->addr1) ? trim($addr->addr1) : trim($addr->addr ?? '');
                $addr2 = !empty($addr->addr2) ? trim($addr->addr2) : trim($addr->locality ?? ($addr->street ?? ''));
                $city  = !empty($addr->city) ? trim($addr->city) : trim($addr->district ?? '');
                $pin   = !empty($addr->pincode) ? trim($addr->pincode) : trim($addr->pinc ?? '');

                $this->addAdditionalPartySite(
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
            } catch (\Throwable $e) {
                Log::warning("ensureCustomerFromGstin: additional site add failed for {$gstin}: " . $e->getMessage());
            }
        }
    }

    // Persist to local tables, same as SyncExistingCustomersCommand::saveToLocalTables()
    if (!$result['already_exists']) {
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
            Log::warning("ensureCustomerFromGstin: could not write local tables for {$gstin}: " . $e->getMessage());
        }
    }

    return $result;
}
    // ================================================================
    // CENTRAL DB SAVE METHODS
    // ================================================================

    /**
     * GSTIN is no longer expected in $payload — it's looked up from
     * cpdb.dbo.mst_gst_lookup by PAN (mst_gst_lookup.pan -> mst_gst_lookup.gstin),
     * on the default connection (same DB as cpdb.dbo.branches, same lookup table
     * used in reverse by syncB2bSaleBill()).
     */
    protected function saveParty(array $payload): array
    {
        $gstLookup = DB::table('mst_gst_lookup')
            ->where('pan', trim($payload['taxpayer_id']))
            ->first();

        $gstin = $gstLookup->gstin ?? null;

        DB::connection('sqlsrv')->table('oracle_parties')->updateOrInsert(
            ['party_number' => $payload['party_number']],
            [
                'organization_name' => $payload['organization_name'],
                'taxpayer_id'       => $payload['taxpayer_id'],
                'gstin'             => $gstin,
                'party_usage_code'  => 'EXTERNAL_LEGAL_ENTITY',
                'status'            => 'PENDING',
                'updated_at'        => now(),
            ]
        );

        return (array) DB::connection('sqlsrv')->table('oracle_parties')
            ->where('party_number', $payload['party_number'])
            ->first();
    }

    protected function saveAccount(array $payload, string $partyId): array
    {
        DB::connection('sqlsrv')->table('oracle_accounts')->updateOrInsert(
            ['account_number' => $payload['party_number']],
            [
                'party_id'      => $partyId,
                'account_name'  => $payload['organization_name'],
                'customer_type' => 'R',
                'status'        => 'A',
                'updated_at'    => now(),
            ]
        );

        return (array) DB::connection('sqlsrv')->table('oracle_accounts')
            ->where('account_number', $payload['party_number'])
            ->first();
    }

protected function savePartySite(array $payload, string $partyId): array
{
    // FIX: party_number ek unique key nahi hai jab customer ke multiple sites
    // hon (additional sites addAdditionalPartySite() se insert hoti hain).
    // updateOrInsert() ka blind party_number-match saari matching rows update
    // kar deta tha, jisse doosre sites ka address1 overwrite ho jata tha
    // (confirmed: party 30035, site 5167 ka address 5166 se overwrite hua tha).
    // Ab sirf sabse purani (primary) row target karte hain, by `id`.
    $existing = DB::connection('sqlsrv')->table('oracle_party_sites')
        ->where('party_number', $payload['party_number'])
        ->orderBy('id')
        ->first();

    if ($existing) {
        DB::connection('sqlsrv')->table('oracle_party_sites')
            ->where('id', $existing->id)
            ->update([
                'party_id'     => $partyId,
                'address_type' => 'BILL_TO',
                'address1'     => $payload['address1'],
                'address2'     => $payload['address2'],
                'city'         => $payload['city'],
                'state'        => $payload['state'],
                'country'      => $payload['country'] ?? 'IN',
                'postal_code'  => $payload['postal_code'],
                'updated_at'   => now(),
            ]);
    } else {
        DB::connection('sqlsrv')->table('oracle_party_sites')->insert([
            'party_number' => $payload['party_number'],
            'party_id'     => $partyId,
            'address_type' => 'BILL_TO',
            'address1'     => $payload['address1'],
            'address2'     => $payload['address2'],
            'city'         => $payload['city'],
            'state'        => $payload['state'],
            'country'      => $payload['country'] ?? 'IN',
            'postal_code'  => $payload['postal_code'],
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);
    }

    return (array) DB::connection('sqlsrv')->table('oracle_party_sites')
        ->where('party_number', $payload['party_number'])
        ->orderBy('id')
        ->first();
}

    // ================================================================
    // ORACLE API METHODS
    // ================================================================

    /**
     * Checks if a party already exists in Oracle — by TaxpayerIdentificationNumber (PAN) first,
     * and by PartyNumber second.
     *
     * UPDATED (24-Aug-2026): the second check (by PartyNumber) is essential because
     * party_number is generated deterministically from mst_gst_lookup.id (e.g. '30013').
     * Parties created BEFORE the PAN switch have TaxpayerIdentificationNumber = old GST
     * value, so a PAN-only search misses them, and createParty() then fails with
     * "A record with the value 30013 already exists" (party_number collision in Oracle).
     */
    protected function findExistingParty(string $taxpayerId, ?string $partyNumber = null): ?array
    {
        $response = $this->api->callRest('ORACLE_PARTY_CREATE', [], [
            'q' => "TaxpayerIdentificationNumber='{$taxpayerId}'",
        ]);

        if (!$response->successful()) {
            throw new \RuntimeException("Oracle Party lookup failed: " . $response->body());
        }

        $items = $response->json('items') ?? [];

        if (empty($items) && $partyNumber) {
            $response2 = $this->api->callRest('ORACLE_PARTY_CREATE', [], [
                'q' => "PartyNumber='{$partyNumber}'",
            ]);

            if (!$response2->successful()) {
                throw new \RuntimeException("Oracle Party lookup (by PartyNumber) failed: " . $response2->body());
            }

            $items = $response2->json('items') ?? [];
        }

        if (empty($items)) return null;

        return [
            'party_id'     => (string) ($items[0]['PartyId'] ?? ''),
            'party_number' => (string) ($items[0]['PartyNumber'] ?? ''),
        ];
    }

    protected function createParty(array $payload): array
    {
        $body = [
            'PartyNumber'                   => $payload['party_number'],
            'OrganizationName'               => $payload['organization_name'],
            'PartyUsageCode'                  => 'EXTERNAL_LEGAL_ENTITY',
            'TaxpayerIdentificationNumber'     => $payload['taxpayer_id'],
            'Address' => [[
                'AddressType'     => 'BILL_TO',
                'Address1'        => $payload['address1'],
                'Address2'        => $payload['address2'],
                'City'            => $payload['city'],
                'Country'         => $payload['country'] ?? 'IN',
                'PostalCode'      => $payload['postal_code'],
                'State'           => $payload['state'],
                'PartySiteName'   => $payload['city'],
                'StartDateActive' => now()->subDay()->toDateString(),
            ]],
        ];

        $response = $this->api->callRest('ORACLE_PARTY_CREATE', $body);

        if (!$response->successful()) {
            throw new \RuntimeException("Oracle Party creation failed [{$response->status()}]: " . $response->body());
        }

        $data = $response->json();

        return [
            'party_id'     => (string) $data['PartyId'],
            'party_number' => (string) $data['PartyNumber'],
        ];
    }

    protected function createCustomerAccount(string $partyId, string $partyNumber, string $accountName): array
    {
        $xml = <<<XML
<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"
    xmlns:typ="http://xmlns.oracle.com/apps/cdm/foundation/parties/customerAccountService/applicationModule/types/"
    xmlns:cus="http://xmlns.oracle.com/apps/cdm/foundation/parties/customerAccountService/">
   <soapenv:Header/>
   <soapenv:Body>
      <typ:createCustomerAccount>
         <typ:customerAccount>
            <cus:PartyId>{$partyId}</cus:PartyId>
            <cus:AccountName>{$accountName}</cus:AccountName>
            <cus:AccountNumber>{$partyNumber}</cus:AccountNumber>
            <cus:CustomerType>R</cus:CustomerType>
            <cus:CreatedByModule>HZ_WS</cus:CreatedByModule>
         </typ:customerAccount>
      </typ:createCustomerAccount>
   </soapenv:Body>
</soapenv:Envelope>
XML;

        $xmlResponse = $this->api->callSoap('ORACLE_ACCOUNT_CREATE', $xml, 'createCustomerAccount');

        return [
            'customer_account_id' => (string) ($xmlResponse->xpath('//*[local-name()="CustomerAccountId"]')[0] ?? ''),
            'account_number'      => (string) ($xmlResponse->xpath('//*[local-name()="AccountNumber"]')[0] ?? $partyNumber),
        ];
    }

    protected function getPartySite(string $partyNumber): array
    {
        $config = $this->api->getConfig('ORACLE_PARTY_CREATE');
        $url = rtrim($config->base_url, '/') . "/crmRestApi/resources/11.13.18.05/hubOrganizations/{$partyNumber}/child/Address";

        Log::info("Oracle REST Request [ORACLE_PARTY_CREATE :: getPartySite]", ['url' => $url]);

        $response = Http::withBasicAuth($config->username, $config->password)->get($url);

        Log::info("Oracle REST Response [ORACLE_PARTY_CREATE :: getPartySite]", [
            'status' => $response->status(),
            'body'   => $response->json() ?? $response->body(),
        ]);

        if (!$response->successful()) {
            throw new \RuntimeException("Oracle Address lookup failed: " . $response->body());
        }

        $items = $response->json('items') ?? [];
        if (empty($items)) {
            throw new \RuntimeException("No address found for party {$partyNumber}.");
        }

        $item = $items[0];

        return [
            'party_id'      => (string) $item['PartyId'],
            'party_site_id' => (string) $item['AddressId'],
            'location_id'   => (string) $item['LocationId'],
            'site_number'   => (string) $item['AddressNumber'],
        ];
    }

    /**
     * mergeCustomerAccount — creates the BILL_TO Customer Account Site (MANDATORY step).
     *
     * Location for BOTH the BILL_TO and SHIP_TO uses is $siteNumber — the same
     * site_number value that gets written to oracle_party_sites / oracle_account_sites
     * in the central DB. Bill To and Ship To resolve to the SAME location, but that
     * location is the site number, not the party number.
     */
    protected function createBillToAccountSite(string $customerAccountId, string $partyId, string $partySiteId, string $partyNumber, string $siteNumber): array
    {
        $setId = $this->getSetId();

        // --- Step 1: Create the Customer Account Site with a BILL_TO use ---
        $xml = <<<XML
<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"
    xmlns:typ="http://xmlns.oracle.com/apps/cdm/foundation/parties/customerAccountService/applicationModule/types/"
    xmlns:cus="http://xmlns.oracle.com/apps/cdm/foundation/parties/customerAccountService/">
   <soapenv:Header/>
   <soapenv:Body>
      <typ:mergeCustomerAccount>
         <typ:customerAccount>
            <cus:CustomerAccountId>{$customerAccountId}</cus:CustomerAccountId>
            <cus:PartyId>{$partyId}</cus:PartyId>
            <cus:CreatedByModule>HZ_WS</cus:CreatedByModule>
            <cus:CustomerAccountSite>
               <cus:PartySiteId>{$partySiteId}</cus:PartySiteId>
               <cus:CreatedByModule>HZ_WS</cus:CreatedByModule>
               <cus:SetId>{$setId}</cus:SetId>
               <cus:CustomerAccountSiteUse>
                  <cus:SiteUseCode>BILL_TO</cus:SiteUseCode>
                  <cus:Location>{$siteNumber}</cus:Location>
                  <cus:PrimaryFlag>true</cus:PrimaryFlag>
                  <cus:CreatedByModule>HZ_WS</cus:CreatedByModule>
               </cus:CustomerAccountSiteUse>
            </cus:CustomerAccountSite>
         </typ:customerAccount>
      </typ:mergeCustomerAccount>
   </soapenv:Body>
</soapenv:Envelope>
XML;

        $billToResponse = $this->api->callSoap('ORACLE_ACCOUNT_CREATE', $xml, 'mergeCustomerAccount (create site + BillTo use)');

        $customerAccountSiteId = (string) ($billToResponse->xpath('//*[local-name()="CustomerAccountSiteId"]')[0] ?? '');
        $billToSiteUseId       = (string) ($billToResponse->xpath('//*[local-name()="SiteUseId"]')[0] ?? '');

        // --- Step 2: Add a new SHIP_TO use inside the SAME site (CustomerAccountSiteId) ---
        $shipXml = <<<XML
<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"
    xmlns:typ="http://xmlns.oracle.com/apps/cdm/foundation/parties/customerAccountService/applicationModule/types/"
    xmlns:cus="http://xmlns.oracle.com/apps/cdm/foundation/parties/customerAccountService/">
   <soapenv:Header/>
   <soapenv:Body>
      <typ:mergeCustomerAccount>
         <typ:customerAccount>
            <cus:CustomerAccountId>{$customerAccountId}</cus:CustomerAccountId>
            <cus:CustomerAccountSite>
               <cus:CustomerAccountSiteId>{$customerAccountSiteId}</cus:CustomerAccountSiteId>
               <cus:CustomerAccountSiteUse>
                  <cus:SiteUseCode>SHIP_TO</cus:SiteUseCode>
                  <cus:Location>{$siteNumber}</cus:Location>
                  <cus:PrimaryFlag>true</cus:PrimaryFlag>
                  <cus:CreatedByModule>HZ_WS</cus:CreatedByModule>
               </cus:CustomerAccountSiteUse>
            </cus:CustomerAccountSite>
         </typ:customerAccount>
      </typ:mergeCustomerAccount>
   </soapenv:Body>
</soapenv:Envelope>
XML;

        $shipToResponse = $this->api->callSoap('ORACLE_ACCOUNT_CREATE', $shipXml, 'mergeCustomerAccount (add ShipTo use)');

        $shipToSiteUseId = (string) ($shipToResponse->xpath('//*[local-name()="SiteUseId"]')[0] ?? '');

        // --- Step 3: Mapping — set BillToSiteUseId on the SHIP_TO use record = BILL_TO's SiteUseId ---
        $mapXml = <<<XML
<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"
    xmlns:typ="http://xmlns.oracle.com/apps/cdm/foundation/parties/customerAccountService/applicationModule/types/"
    xmlns:cus="http://xmlns.oracle.com/apps/cdm/foundation/parties/customerAccountService/">
   <soapenv:Header/>
   <soapenv:Body>
      <typ:mergeCustomerAccount>
         <typ:customerAccount>
            <cus:CustomerAccountId>{$customerAccountId}</cus:CustomerAccountId>
            <cus:CustomerAccountSite>
               <cus:CustomerAccountSiteId>{$customerAccountSiteId}</cus:CustomerAccountSiteId>
               <cus:CustomerAccountSiteUse>
                  <cus:SiteUseId>{$shipToSiteUseId}</cus:SiteUseId>
                  <cus:BillToSiteUseId>{$billToSiteUseId}</cus:BillToSiteUseId>
               </cus:CustomerAccountSiteUse>
            </cus:CustomerAccountSite>
         </typ:customerAccount>
      </typ:mergeCustomerAccount>
   </soapenv:Body>
</soapenv:Envelope>
XML;

        $this->api->callSoap('ORACLE_ACCOUNT_CREATE', $mapXml, 'mergeCustomerAccount (map BillTo-ShipTo)');

        return [
            'customer_account_site_id' => $customerAccountSiteId,
            'bill_to_site_use_id'      => $billToSiteUseId,
            'ship_to_site_use_id'      => $shipToSiteUseId,
            'set_id'                   => $setId,
        ];
    }

    /** SetId lookup for HZ_CUSTOMER_ACCOUNT_SITE */
    protected function getSetId(): string
    {
        $response = $this->api->callRest('ORACLE_SET_ID', [], [
            'q' => "ReferenceGroupName='HZ_CUSTOMER_ACCOUNT_SITE'",
        ]);

        if (!$response->successful()) {
            throw new \RuntimeException("Oracle SetId lookup failed: " . $response->body());
        }

        $items = $response->json('items') ?? [];
        if (empty($items)) {
            throw new \RuntimeException("No SetId found for HZ_CUSTOMER_ACCOUNT_SITE.");
        }

        return (string) $items[0]['SetId'];
    }

    protected function createReferenceAccounts(string $partyNumber, string $accountNumber, string $siteNumber): void
    {
        $revenueCcid    = '10.10702002.00.00.000.410105.00.0000.0000';
        $receivableCcid = '10.10902003.00.00.000.120301.00.0000.0000';
        $businessUnit   = 'M99 BU';

        $xml = <<<XML
<soapenv:Envelope xmlns:cus="http://xmlns.oracle.com/apps/financials/receivables/customers/customerProfileService/"
    xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"
    xmlns:typ="http://xmlns.oracle.com/apps/financials/receivables/customers/customerProfileService/types/">
   <soapenv:Header/>
   <soapenv:Body>
      <typ:createReferenceAccountsForBillToSite>
         <typ:referenceAccounts>
            <cus:CustomerNumber>{$partyNumber}</cus:CustomerNumber>
            <cus:CustomerAccountNumber>{$accountNumber}</cus:CustomerAccountNumber>
            <cus:CustomerSiteNumber>{$siteNumber}</cus:CustomerSiteNumber>
            <cus:BusinessUnit>{$businessUnit}</cus:BusinessUnit>
            <cus:RevenueAccountCodeCombination>{$revenueCcid}</cus:RevenueAccountCodeCombination>
            <cus:ReceivableAccountCodeCombination>{$receivableCcid}</cus:ReceivableAccountCodeCombination>
         </typ:referenceAccounts>
      </typ:createReferenceAccountsForBillToSite>
   </soapenv:Body>
</soapenv:Envelope>
XML;

        $this->api->callSoap('ORACLE_REF_ACCOUNTS', $xml, 'createReferenceAccountsForBillToSite');
    }

    // ================================================================
    // TAX PROFILE + REGISTRATIONS (GSTIN / PAN) FOR A PARTY SITE
    // ================================================================

    /**
     * Checks if a Party Site Tax Profile already exists in Oracle for this
     * PartyId + PartySiteNumber, so we never try to create a duplicate (Oracle
     * rejects that with an error, e.g. because an earlier attempt created one
     * in Oracle but failed before it got saved locally).
     */
    protected function findExistingPartyTaxProfile(string $partyNumber, string $partySiteNumber): ?array
    {
        $config = $this->api->getConfig('ORACLE_PARTY_CREATE');
        $url = rtrim($config->base_url, '/') . '/fscmRestApi/resources/11.13.18.05/partyTaxProfiles';

        $response = Http::withBasicAuth($config->username, $config->password)->get($url, [
            'q' => "PartyNumber={$partyNumber};PartySiteNumber='{$partySiteNumber}'",
        ]);

        Log::info("Oracle REST Response [ORACLE_PARTY_CREATE :: findExistingPartyTaxProfile]", [
            'status' => $response->status(),
            'body'   => $response->json() ?? $response->body(),
        ]);

        if (!$response->successful()) {
            // Lookup failing shouldn't block the flow — fall through and let
            // createPartyTaxProfile() attempt a normal create.
            return null;
        }

        $items = $response->json('items') ?? [];
        if (empty($items)) {
            return null;
        }

        return [
            'party_tax_profile_id' => (string) ($items[0]['PartyTaxProfileId'] ?? ''),
        ];
    }

    /**
     * Creates a Party Site Tax Profile in Oracle — required before any tax
     * registration (GSTIN or PAN) can be attached to that site. Returns the
     * PartyTaxProfileId from the response.
     *
     * NOTE: reuses the same host/credentials config as ORACLE_PARTY_CREATE
     * (base_url), just against the fscmRestApi module instead of crmRestApi —
     * confirm this is correct if tax endpoints live under a different config
     * key in your setup.
     */
    protected function createPartyTaxProfile(string $partyNumber, string $partySiteNumber): array
    {
        $config = $this->api->getConfig('ORACLE_PARTY_CREATE');
        $url = rtrim($config->base_url, '/') . '/fscmRestApi/resources/11.13.18.05/partyTaxProfiles';

        $body = [
            'PartyNumber'                 => (int) $partyNumber,
            'PartySiteNumber'             => $partySiteNumber,
            'PartyTypeCode'               => 'THIRD_PARTY_SITE',
            'ProcessForApplicabilityFlag' => true,
            'AllowOffsetTaxFlag'          => false,
            'UseLeAsSubscriberFlag'       => false,
        ];

        Log::info("Oracle REST Request [ORACLE_PARTY_CREATE :: createPartyTaxProfile]", ['url' => $url, 'body' => $body]);

        $response = Http::withBasicAuth($config->username, $config->password)->post($url, $body);

        Log::info("Oracle REST Response [ORACLE_PARTY_CREATE :: createPartyTaxProfile]", [
            'status' => $response->status(),
            'body'   => $response->json() ?? $response->body(),
        ]);

        if (!$response->successful()) {
            throw new \RuntimeException("Oracle Party Tax Profile creation failed [{$response->status()}]: " . $response->body());
        }

        $data = $response->json();

        return [
            'party_tax_profile_id' => (string) ($data['PartyTaxProfileId'] ?? ''),
        ];
    }

    /**
     * Checks if a Tax Registration already exists in Oracle for this
     * PartyTaxProfileId + TaxRegimeCode, so we never try to create a duplicate.
     */
    protected function findExistingTaxRegistration(string $partyTaxProfileId, string $taxRegimeCode): ?array
    {
        $config = $this->api->getConfig('ORACLE_PARTY_CREATE');
        $url = rtrim($config->base_url, '/') . '/fscmRestApi/resources/11.13.18.05/taxRegistrations';

        $response = Http::withBasicAuth($config->username, $config->password)->get($url, [
            'q' => "PartyTaxProfileId={$partyTaxProfileId};TaxRegimeCode='{$taxRegimeCode}'",
        ]);

        Log::info("Oracle REST Response [ORACLE_PARTY_CREATE :: findExistingTaxRegistration]", [
            'status' => $response->status(),
            'body'   => $response->json() ?? $response->body(),
        ]);

        if (!$response->successful()) {
            return null;
        }

        $items = $response->json('items') ?? [];
        if (empty($items)) {
            return null;
        }

        return [
            // TODO: confirm the actual identifier field Oracle returns — adjust once confirmed.
            'tax_registration_id' => (string) ($items[0]['TaxRegistrationId'] ?? $items[0]['RegistrationId'] ?? ''),
        ];
    }

    /**
     * Creates a Tax Registration (GSTIN or PAN) under an existing Party Tax Profile.
     *
     * @param string $taxRegimeCode        'INDIA GST' for GSTIN, 'INDIA_TDS' for PAN
     * @param string $registrationTypeCode 'GSTIN' or 'PAN'
     */
    protected function createTaxRegistration(
        string $partyTaxProfileId,
        string $partySiteNumber,
        string $taxRegimeCode,
        string $registrationNumber,
        string $registrationTypeCode
    ): array {
        $config = $this->api->getConfig('ORACLE_PARTY_CREATE');
        $url = rtrim($config->base_url, '/') . '/fscmRestApi/resources/11.13.18.05/taxRegistrations';

        $body = [
            'PartyTaxProfileId'       => (int) $partyTaxProfileId,
            'PartyTypeCode'           => 'THIRD_PARTY_SITE',
            'PartySiteNumber'         => $partySiteNumber,
            'TaxRegimeCode'           => $taxRegimeCode,
            'RegistrationNumber'      => $registrationNumber,
            'RegistrationTypeCode'    => $registrationTypeCode,
            'RegistrationStatusCode'  => 'REGISTERED',
            'EffectiveFrom'           => now()->toDateString(),
            'DefaultRegistrationFlag' => false,
            'RoundingRuleCode'        => 'NEAREST',
        ];

        Log::info("Oracle REST Request [ORACLE_PARTY_CREATE :: createTaxRegistration :: {$registrationTypeCode}]", ['url' => $url, 'body' => $body]);

        $response = Http::withBasicAuth($config->username, $config->password)->post($url, $body);

        Log::info("Oracle REST Response [ORACLE_PARTY_CREATE :: createTaxRegistration :: {$registrationTypeCode}]", [
            'status' => $response->status(),
            'body'   => $response->json() ?? $response->body(),
        ]);

        if (!$response->successful()) {
            throw new \RuntimeException("Oracle Tax Registration ({$registrationTypeCode}) creation failed [{$response->status()}]: " . $response->body());
        }

        $data = $response->json();

        return [
            // TODO: confirm the actual identifier field Oracle returns for a tax
            // registration (commonly TaxRegistrationId / RegistrationId) — adjust
            // the key(s) below once confirmed against a real response.
            'tax_registration_id' => (string) ($data['TaxRegistrationId'] ?? $data['RegistrationId'] ?? ''),
        ];
    }

    /**
     * Full tax setup for a party site: creates the Party Site Tax Profile, then
     * attaches a GSTIN registration (if a GSTIN is supplied) and/or a PAN
     * registration (if a PAN is supplied), saving each step to the central DB.
     *
     * @param string      $partyId          Oracle PartyId
     * @param string      $partyNumber      Oracle PartyNumber (for linking in central DB)
     * @param string      $partySiteNumber  Oracle PartySiteNumber (AddressNumber) the profile is created against
     * @param string|null $gstin            GSTIN to register (TaxRegimeCode INDIA GST / RegistrationTypeCode GSTIN)
     * @param string|null $pan              PAN to register (TaxRegimeCode INDIA_TDS / RegistrationTypeCode PAN)
     */
    public function syncPartyTaxProfile(
        string $partyId,
        string $partyNumber,
        string $partySiteNumber,
        ?string $gstin = null,
        ?string $pan = null
    ): array {
        // STEP 1: Party Site Tax Profile — check Oracle first (in case an earlier
        // attempt already created one there but failed before it got saved locally).
        // Oracle expects PartyNumber here, not PartyId.
        $existingProfile = $this->findExistingPartyTaxProfile($partyNumber, $partySiteNumber);
        $profile = $existingProfile ?? $this->createPartyTaxProfile($partyNumber, $partySiteNumber);

        DB::connection('sqlsrv')->table('oracle_party_tax_profiles')->updateOrInsert(
            ['party_site_number' => $partySiteNumber],
            [
                'party_id'             => $partyId,
                'party_number'         => $partyNumber,
                'party_tax_profile_id' => $profile['party_tax_profile_id'],
                'status'               => 'ACTIVE',
                'updated_at'           => now(),
            ]
        );

        $result = [
            'party_tax_profile_id' => $profile['party_tax_profile_id'],
        ];

        // STEP 2: GSTIN registration — check Oracle first, same reasoning as above.
        if (!empty($gstin)) {
            $existingGstReg = $this->findExistingTaxRegistration($profile['party_tax_profile_id'], 'INDIA GST');
            $gstReg = $existingGstReg ?? $this->createTaxRegistration(
                $profile['party_tax_profile_id'],
                $partySiteNumber,
                'INDIA GST',
                $gstin,
                'GSTIN'
            );

            DB::connection('sqlsrv')->table('oracle_tax_registrations')->updateOrInsert(
                [
                    'party_tax_profile_id' => $profile['party_tax_profile_id'],
                    'tax_regime_code'      => 'INDIA GST',
                ],
                [
                    'party_site_number'        => $partySiteNumber,
                    'registration_type_code'   => 'GSTIN',
                    'registration_number'      => $gstin,
                    'registration_status_code' => 'REGISTERED',
                    'effective_from'           => now()->toDateString(),
                    'oracle_registration_id'   => $gstReg['tax_registration_id'],
                    'updated_at'               => now(),
                ]
            );

            $result['gstin_registration_id'] = $gstReg['tax_registration_id'];
        }

        // STEP 3: PAN registration — check Oracle first, same reasoning as above.
        if (!empty($pan)) {
            $existingPanReg = $this->findExistingTaxRegistration($profile['party_tax_profile_id'], 'INDIA_TDS');
            $panReg = $existingPanReg ?? $this->createTaxRegistration(
                $profile['party_tax_profile_id'],
                $partySiteNumber,
                'INDIA_TDS',
                $pan,
                'PAN'
            );

            DB::connection('sqlsrv')->table('oracle_tax_registrations')->updateOrInsert(
                [
                    'party_tax_profile_id' => $profile['party_tax_profile_id'],
                    'tax_regime_code'      => 'INDIA_TDS',
                ],
                [
                    'party_site_number'        => $partySiteNumber,
                    'registration_type_code'   => 'PAN',
                    'registration_number'      => $pan,
                    'registration_status_code' => 'REGISTERED',
                    'effective_from'           => now()->toDateString(),
                    'oracle_registration_id'   => $panReg['tax_registration_id'],
                    'updated_at'               => now(),
                ]
            );

            $result['pan_registration_id'] = $panReg['tax_registration_id'];
        }

        return $result;
    }

    /**
     * Syncs Tax Profiles + Registrations for EVERY site a party has in the local
     * oracle_party_sites table, skipping sites that already have a profile.
     *
     * This is the single place that should be called whenever a party's sites may
     * have changed — new customer creation, an existing customer, or after adding
     * an additional site — so no site is ever left without a Tax Profile, no matter
     * which entry point created it.
     *
     * @return array site_number => party_tax_profile_id, for every site found
     */
    public function syncAllPartyTaxProfiles(string $partyId, string $partyNumber, ?string $gstin, ?string $pan): array
    {
        $siteNumbers = DB::connection('sqlsrv')->table('oracle_party_sites')
            ->where('party_number', $partyNumber)
            ->whereNotNull('site_number')
            ->pluck('site_number')
            ->unique()
            ->values();

        $taxProfilesBySite = [];

        foreach ($siteNumbers as $siteNumberForTax) {
            // Skip sites that already have a Tax Profile — keeps this idempotent
            // across repeated calls and avoids re-creating profiles in Oracle.
            $existingProfile = DB::connection('sqlsrv')->table('oracle_party_tax_profiles')
                ->where('party_site_number', $siteNumberForTax)
                ->first();

            if ($existingProfile && !empty($existingProfile->party_tax_profile_id)) {
                $taxProfilesBySite[$siteNumberForTax] = $existingProfile->party_tax_profile_id;
                continue;
            }

            // Per-site try/catch: one site's Tax Profile failing (e.g. Oracle already
            // has one from a previous partial run) shouldn't stop the rest of the
            // party's sites from being synced. Log the real Oracle error so the
            // actual cause is visible instead of it silently vanishing.
            try {
                $taxResult = $this->syncPartyTaxProfile($partyId, $partyNumber, $siteNumberForTax, $gstin, $pan);
                $taxProfilesBySite[$siteNumberForTax] = $taxResult['party_tax_profile_id'] ?? null;
            } catch (\Throwable $e) {
                Log::error("syncPartyTaxProfile failed for party [{$partyNumber}] site [{$siteNumberForTax}]: " . $e->getMessage());
                $taxProfilesBySite[$siteNumberForTax] = null;
            }
        }

        return $taxProfilesBySite;
    }

    // ================================================================
    // B2B SALE BILL → ORACLE AR INVOICE PUSH (generic version)
    // ================================================================

    /**
     * Saves in the central DB first, then pushes the invoice to Oracle AR.
     *
     * @param array  $posInvoice              Full POS invoice data (head + items)
     * @param string $customerAccountNumber   Account number registered in Oracle (party_number)
     */
    public function syncArInvoice(array $posInvoice, string $customerAccountNumber): array
    {
        $invoiceNo = $posInvoice['head']['invoice_no'];

        // Save in central DB first
        DB::connection('sqlsrv')->table('oracle_ar_invoices')->updateOrInsert(
            ['pos_invoice_no' => $invoiceNo],
            [
                'customer_account_number' => $customerAccountNumber,
                'status'                  => 'PENDING',
                'updated_at'              => now(),
            ]
        );

        try {
            $result = $this->createArInvoice($posInvoice, $customerAccountNumber);

            DB::connection('sqlsrv')->table('oracle_ar_invoices')
                ->where('pos_invoice_no', $invoiceNo)
                ->update([
                    'oracle_invoice_id'  => $result['invoice_id'],
                    'transaction_number' => $result['transaction_no'],
                    'status'             => 'SYNCED',
                    'updated_at'         => now(),
                ]);

            return $result;

        } catch (\Throwable $e) {
            DB::connection('sqlsrv')->table('oracle_ar_invoices')
                ->where('pos_invoice_no', $invoiceNo)
                ->update(['status' => 'FAILED', 'last_error' => $e->getMessage(), 'updated_at' => now()]);

            Log::error("syncArInvoice failed [{$invoiceNo}]: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Pushes a B2B sale bill to Oracle as an AR Invoice (generic version, expects a
     * pre-assembled $posInvoice array).
     *
     * @param array $posInvoice  Full POS invoice data (head + items)
     * @param string $customerAccountNumber  Account number registered in Oracle (party_number)
     */
    public function createArInvoice(array $posInvoice, string $customerAccountNumber): array
    {
        $head  = $posInvoice['head'];
        $items = $posInvoice['items'];

        $lines = [];
        foreach ($items as $item) {
            $lines[] = [
                'LineNumber'            => count($lines) + 1,
                'LineType'              => 'LINE',
                'Description'           => $item['print_desc'] ?? $item['item_name'],
                'Quantity'              => $item['qty'],
                'UnitSellingPrice'      => $item['rate'],
                'TaxClassificationCode' => $this->mapTaxClassification($item['tax_percent']),
                // Same Revenue CCID used in the reference-accounts step, to keep GL posting consistent
                'AccountingRuleName'    => null,
                'MemoLineName'          => null,
            ];
        }

        $body = [
            'BusinessUnit'          => 'M99 BU',
            'TransactionSource'     => 'M99_POS_INTERFACE', // Must already be defined as a Transaction Source in Oracle
            'TransactionType'       => 'Standard Invoice',
            'CustomerAccountNumber' => $customerAccountNumber,
            'CustomerSiteUseId'     => null, // to be populated from oracle_account_sites once wired up
            'TransactionNumber'     => $head['invoice_no'],
            'TransactionDate'       => substr($head['pos_bill_saved_at'], 0, 10),
            'CurrencyCode'          => 'INR',
            'Comments'              => "POS Bill Sync - Branch {$head['branch_code']} - {$head['invoice_no']}",
            'receivablesInvoiceLines' => $lines,
        ];

        $response = $this->api->callRest('ORACLE_AR_INVOICE', $body);

        if (!$response->successful()) {
            throw new \RuntimeException("Oracle AR Invoice creation failed [{$response->status()}]: " . $response->body());
        }

        $data = $response->json();

        Log::info("Oracle AR Invoice raw response [createArInvoice]", ['data' => $data]);

        return [
            'invoice_id'     => $data['CustomerTransactionId'] ?? null,
            'transaction_no' => $data['TransactionNumber'] ?? $head['invoice_no'],
        ];
    }

    /** Maps POS tax_percent to an Oracle tax classification code (adjust per your Oracle tax setup) */
    protected function mapTaxClassification(float $taxPercent): string
    {
        return match (true) {
            $taxPercent == 0.0  => 'EXEMPT',
            $taxPercent == 5.0  => 'GST_5',
            $taxPercent == 12.0 => 'GST_12',
            $taxPercent == 18.0 => 'GST_18',
            $taxPercent == 28.0 => 'GST_28',
            default => 'GST_18',
        };
    }

    /**
     * Adds a new address/site under an existing party, and makes it fully
     * billing-capable — Account Site + BILL_TO/SHIP_TO use + Reference Accounts.
     * Central DB gets rows in both oracle_party_sites and oracle_account_sites.
     */
    public function addAdditionalPartySite(
        string $partyNumber,
        string $partyId,
        string $customerAccountId,
        string $accountNumber,
        array $addressPayload
    ): array {
        // STEP 1: Create a new address under the party
        $config = $this->api->getConfig('ORACLE_PARTY_CREATE');
        $url = rtrim($config->base_url, '/') . "/crmRestApi/resources/11.13.18.05/hubOrganizations/{$partyNumber}/child/Address";

        $body = [
            'AddressType'     => 'BILL_TO',
            'Address1'        => $addressPayload['address1'],
            'Address2'        => $addressPayload['address2'],
            'City'            => $addressPayload['city'],
            'Country'         => $addressPayload['country'] ?? 'IN',
            'PostalCode'      => $addressPayload['postal_code'],
            'State'           => $addressPayload['state'],
            'PartySiteName'   => $addressPayload['site_name'],
            'StartDateActive' => now()->subDay()->toDateString(),
        ];

        Log::info("Oracle REST Request [ORACLE_PARTY_CREATE :: addAdditionalPartySite]", ['url' => $url, 'body' => $body]);

        $response = Http::withBasicAuth($config->username, $config->password)->post($url, $body);

        Log::info("Oracle REST Response [ORACLE_PARTY_CREATE :: addAdditionalPartySite]", [
            'status' => $response->status(),
            'body'   => $response->json() ?? $response->body(),
        ]);

        if (!$response->successful()) {
            throw new \RuntimeException("Additional address creation failed [{$response->status()}]: " . $response->body());
        }

        $data = $response->json();
        $partySiteId = (string) $data['AddressId'];
        $siteNumber  = (string) ($data['AddressNumber'] ?? null);

        // Save the party_sites row in the central DB
        DB::connection('sqlsrv')->table('oracle_party_sites')->insert([
            'party_id'      => $partyId,
            'party_number'  => $partyNumber,
            'party_site_id' => $partySiteId,
            'location_id'   => (string) ($data['LocationId'] ?? null),
            'site_number'   => $siteNumber,
            'address_type'  => 'BILL_TO',
            'address1'      => $addressPayload['address1'],
            'address2'      => $addressPayload['address2'],
            'city'          => $addressPayload['city'],
            'state'         => $addressPayload['state'],
            'country'       => $addressPayload['country'] ?? 'IN',
            'postal_code'   => $addressPayload['postal_code'],
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        // STEP 2: Turn this new address into a BILL_TO Account Site (+ SHIP_TO use + mapping)
        // NOTE (24-Aug-2026): Bill To and Ship To now share the same Location (siteNumber) —
        // previously used a unique suffix (partyNumber_siteNumber) to avoid a clash; that
        // workaround is no longer needed since Bill To/Ship To should resolve identically.
        $accountSite = $this->createBillToAccountSite(
            $customerAccountId,
            $partyId,
            $partySiteId,
            $partyNumber,
            $siteNumber
        );

        DB::connection('sqlsrv')->table('oracle_account_sites')->insert([
            'customer_account_id'       => $customerAccountId,
            'customer_account_site_id'  => $accountSite['customer_account_site_id'],
            'party_site_id'             => $partySiteId,
            'set_id'                    => $accountSite['set_id'],
            'set_code'                  => 'M99_IND_BU',
            'bill_to_site_use_id'       => $accountSite['bill_to_site_use_id'],
            'ship_to_site_use_id'       => $accountSite['ship_to_site_use_id'],
            'is_mapped'                 => 1,
            'reference_accounts_created' => 0,
            'created_at'                => now()->subDay()->toDateString(),
            'updated_at'                => now()->subDay()->toDateString(),
        ]);

        // STEP 3: Reference Accounts for this new site
        $this->createReferenceAccounts($partyNumber, $accountNumber, $siteNumber);

        DB::connection('sqlsrv')->table('oracle_account_sites')
            ->where('customer_account_site_id', $accountSite['customer_account_site_id'])
            ->update(['reference_accounts_created' => 1, 'updated_at' => now()]);

        // STEP 4: Party Site Tax Profile + Registrations — for EVERY site this party
        // has (including the one just added above), skipping ones that already have
        // a profile. This backfills any older sites that never got a Tax Profile.
        // GSTIN falls back to the party's saved GSTIN when $addressPayload doesn't
        // supply one; PAN is looked up from the party's existing record (same PAN
        // across all sites).
        $partyRow = DB::connection('sqlsrv')->table('oracle_parties')
            ->where('party_number', $partyNumber)
            ->first();

        $taxProfilesBySite = $this->syncAllPartyTaxProfiles(
            $partyId,
            $partyNumber,
            $addressPayload['gstin'] ?? ($partyRow->gstin ?? null),
            $partyRow->taxpayer_id ?? null
        );

        return [
            'party_site_id'            => $partySiteId,
            'site_number'              => $siteNumber,
            'customer_account_site_id' => $accountSite['customer_account_site_id'],
            'party_tax_profile_id'     => $taxProfilesBySite[$siteNumber] ?? null,
            'tax_profiles'             => $taxProfilesBySite, // site_number => party_tax_profile_id, for ALL sites
        ];
    }

    // ================================================================
    // B2B SALE BILL → ORACLE AR INVOICE (from POS tables directly)
    // Reads from sl_head20262027 + sl_transaction20262027 + oracle_parties.
    //
    // UPDATED (24-Aug-2026) to match the new Oracle payload structure:
    //   - TransactionSource / TransactionType changed to POS_B2B / "B2B & Wholesale POS"
    //   - PaymentTerms and BillToSite added
    //   - receivablesInvoiceLineTaxLines (SGST/CGST/IGST) added per line
    //
    // NOTE: tax column names below (sgst_amount, cgst_amount, igst_amount,
    // sgst_rate, cgst_rate, igst_rate) are ASSUMED — replace in buildTaxLines()
    // once actual sl_transaction20262027 schema is confirmed.
    // Same for m99ItemCatogeryCode, superSaver1, futureDiscount1 — still
    // pending confirmation of their exact source.
    // ================================================================

    /**
     * Resolves the correct BILL_TO site_number for an invoice, by matching the
     * invoice's gst_address (sl_head20262027.gst_address) against the party's
     * sites in oracle_party_sites (substring match against address1 — confirmed
     * pattern: gst_address is the fuller address string, address1 is the site's
     * short address, and gst_address contains address1 as a substring).
     *
     * A matching site is only accepted if it's actually mapped in Oracle —
     * oracle_account_sites.is_mapped = 1 AND reference_accounts_created = 1 —
     * since Oracle rejects AR Invoices whose BillToSite isn't a real, fully
     * set up Customer Account Site (error AR-857620: "The customer bill-to
     * site you entered doesn't exist").
     *
     * Throws if zero or more than one site matches, or if the matching site
     * isn't mapped — rather than silently guessing, since a wrong site_number
     * either fails the same way in Oracle or, worse, succeeds against the
     * wrong site.
     */
    protected function resolveBillToSiteNumber(string $partyNumber, ?string $gstAddress): string
    {
        if (empty($gstAddress)) {
            throw new \RuntimeException("Cannot resolve BillToSite for party [{$partyNumber}]: sl_head20262027.gst_address is empty.");
        }

        $sites = DB::connection('sqlsrv')->table('oracle_party_sites as ops')
            ->join('oracle_account_sites as oas', 'oas.party_site_id', '=', 'ops.party_site_id')
            ->where('ops.party_number', $partyNumber)
            ->select('ops.site_number', 'ops.address1', 'oas.is_mapped', 'oas.reference_accounts_created')
            ->get();

        $matches = $sites->filter(function ($site) use ($gstAddress) {
            return !empty($site->address1) && str_contains($gstAddress, $site->address1);
        });

        if ($matches->isEmpty()) {
            throw new \RuntimeException("No oracle_party_sites address1 for party [{$partyNumber}] matches gst_address [{$gstAddress}] — cannot resolve BillToSite.");
        }

        if ($matches->count() > 1) {
            $siteNumbers = $matches->pluck('site_number')->implode(', ');
            throw new \RuntimeException("Multiple sites for party [{$partyNumber}] match gst_address [{$gstAddress}] (site_numbers: {$siteNumbers}) — cannot resolve BillToSite unambiguously.");
        }

        $site = $matches->first();

        if (!$site->is_mapped || !$site->reference_accounts_created) {
            throw new \RuntimeException("Matched site [{$site->site_number}] for party [{$partyNumber}] is not fully mapped in Oracle (is_mapped=[{$site->is_mapped}], reference_accounts_created=[{$site->reference_accounts_created}]) — cannot use as BillToSite.");
        }

        return (string) $site->site_number;
    }

    /**
     * Assembles the full invoice from sl_head + sl_transaction + oracle_parties,
     * pushes it to Oracle AR Invoices, saves the response, and updates sl_head.
     *
     * @param string      $invoiceNo                     invoice_no from sl_head20262027
     * @param bool        $dryRun                        If true, only logs the built invoice + receipt payloads —
     *                                                     does NOT call Oracle and does NOT touch any DB table.
     * @param string|null $remittanceBankAccountNumber   Market99's NEFT collection bank account number, required
     *                                                     for Step 1 of the receipt flow (see applyReceipt()).
     *                                                     REQUIRED for a real (non-dry-run) push — there is no
     *                                                     default, since Oracle's own sample value was demo data.
     *                                                     For a dry-run, a placeholder is used if omitted so the
     *                                                     invoice preview isn't blocked, but the receipt-create
     *                                                     preview will clearly show the placeholder.
     */
    public function syncB2bSaleBill(string $invoiceNo, bool $dryRun = false, ?string $remittanceBankAccountNumber = null): array
    {
        // STEP 1: Fetch the invoice header from sl_head
        $head = DB::connection('sqlsrv')->table('sl_head20262027')
            ->where('invoice_no', $invoiceNo)
            ->first();

        if (!$head) {
            throw new \RuntimeException("Invoice {$invoiceNo} not found in sl_head20262027.");
        }

        // STEP 2: Match the customer in oracle_parties using PAN
        // NOTE (24-Aug-2026): oracle_parties.taxpayer_id now stores PAN (not GSTIN), because
        // customer creation was switched to send PAN as the TaxpayerIdentificationNumber.
        // sl_head20262027 only has the GST number — PAN is resolved via a lookup against
        // cpdb.dbo.mst_gst_lookup (gstin -> pan), on the default connection (same DB as cpdb.dbo.branches).
        if (empty($head->gst_number)) {
            throw new \RuntimeException("sl_head for invoice {$invoiceNo} has no GST number — cannot resolve PAN for B2B customer match.");
        }

        $gstLookup = DB::table('mst_gst_lookup')
            ->where('gstin', trim($head->gst_number))
            ->first();

        if (!$gstLookup || empty($gstLookup->pan)) {
            throw new \RuntimeException("No PAN found in mst_gst_lookup for GSTIN {$head->gst_number}.");
        }

        $panNumber = trim($gstLookup->pan);

        $party = DB::connection('sqlsrv')->table('oracle_parties')
            ->where('taxpayer_id', $panNumber)
            ->first();

        if (!$party || empty($party->party_number)) {
            throw new \RuntimeException("No party found in oracle_parties for PAN {$panNumber} (GSTIN {$head->gst_number}).");
        }

        // STEP 3: Fetch line items from sl_transaction
        $items = DB::connection('sqlsrv')->table('sl_transaction20262027')
            ->where('invoice_no', $invoiceNo)
            ->get();

        if ($items->isEmpty()) {
            throw new \RuntimeException("No line items found in sl_transaction20262027 for invoice {$invoiceNo}.");
        }

        // STEP 3b: Resolve the correct BILL_TO site_number by matching the
        // invoice's gst_address against this party's mapped sites (see
        // resolveBillToSiteNumber() doc block — fixes AR-857620).
        $billToSiteNumber = $this->resolveBillToSiteNumber($party->party_number, $head->gst_address);

        // STEP 4: Assemble the payload
        $transactionDate = substr($head->pos_bill_saved_at, 0, 10);

        $lines = [];
        foreach ($items as $item) {
            $lines[] = [
                'Description'                  => $item->print_desc ?: $item->item_name,
                'ItemNumber'                    => $item->item_code,
                'UnitOfMeasure'                 => 'Each', 
                'Quantity'                      => (float) $item->qty,
                'UnitSellingPrice'              => (float) $item->rate,
                'LineAmountIncludesTax' =>          'Yes',                      
                'TransacationBusinessCategory'  => 'Sales Transaction',
                'receivablesInvoiceLineDFF'     => [[
                    'm99ItemAttribute'    => $item->item_code,
                    'm99ItemCatogeryCode' => '', 
                    'globalDiscount1'    => (string) ($item->discount ?? 0),
                    'storeDiscount1'     => '',
                    'superSaver1'        => '', 
                    'discountCoupon1'    => (string) ($item->coupon_discount_amt ?? 0),
                    'futureDiscount1'    => '0', 
                ]],
                'receivablesInvoiceLineTaxLines' => $this->buildTaxLines($item),
            ];
        }

        $body = [
            'BusinessUnit'           => 'M99 BU',
            'TransactionSource'      => 'POS_B2B',
            'TransactionType'        => 'B2B & Wholesale POS',
            'TransactionNumber'      => $head->invoice_no,
            'TransactionDate'        => $transactionDate,
            'AccountingDate'         => $transactionDate,
            'InvoiceCurrencyCode'    => 'INR',
            'BillToCustomerNumber'   => $party->party_number,
            'PaymentTerms'           => 'IMMEDIATE',
            'BillToSite'             => $billToSiteNumber, // resolved from gst_address match — see resolveBillToSiteNumber()
            'receivablesInvoiceDFF'  => [[
                'posRefundAmount'      => 0, // No refund_amount column in sl_head20262027 — cn_status handles credit notes separately, confirm if this needs separate logic
                'storecodeB2bInvoice'  => $head->branch_code,
            ]],
            'receivablesInvoiceLines' => $lines,
        ];

        // DRY RUN: log both payloads and return — no DB writes, no Oracle calls
        if ($dryRun) {
            Log::info("[DRY-RUN] Oracle AR Invoice payload [{$invoiceNo}]", ['body' => $body]);

            // Build receipt previews for BOTH steps (create + apply). If no real
            // remittanceBankAccountNumber was passed, use a placeholder so the
            // preview still renders — but it's clearly a placeholder, and a real
            // push will refuse to proceed without the actual value (see below).
            if (empty($remittanceBankAccountNumber)) {
                Log::warning("[DRY-RUN] remittanceBankAccountNumber not supplied [{$invoiceNo}] — receipt-create preview uses a placeholder. A real push REQUIRES Market99's actual NEFT collection bank account number.");
            }
            $previewBankAccount = $remittanceBankAccountNumber ?? 'REMITTANCE_BANK_ACCOUNT_PLACEHOLDER';
            $previewReceiptNumber = 'RCPT_' . $head->invoice_no;

            $receiptCreatePayloadPreview = $this->buildReceiptCreatePayload(
                $previewReceiptNumber,
                $party->party_number,
                (float) ($head->total_amount ?? 0), // sl_head20262027.total_amount
                $transactionDate,
                $previewBankAccount
            );

            // Apply-step preview uses a placeholder CustomerTrxId since no real
            // invoice has actually been pushed to Oracle yet.
            $receiptApplyXmlPreview = $this->buildApplyReceiptXml(
                $previewReceiptNumber,
                $party->party_number,
                'DRY_RUN_PLACEHOLDER_TRX_ID',
                (float) ($head->total_amount ?? 0),
                $transactionDate,
                $transactionDate
            );

            Log::info("[DRY-RUN] Oracle Receipt-create payload [{$invoiceNo}]", ['body' => $receiptCreatePayloadPreview]);
            Log::info("[DRY-RUN] Oracle Receipt-apply payload [{$invoiceNo}]", ['xml' => $receiptApplyXmlPreview]);

            return [
                'dry_run'                => true,
                'invoice_payload'        => $body,
                'receipt_create_payload' => $receiptCreatePayloadPreview,
                'receipt_apply_payload'  => $receiptApplyXmlPreview,
            ];
        }

        // A real push must not proceed without a real remittance bank account
        // number — checked BEFORE touching Oracle or the DB, so we never end up
        // with an invoice successfully created in Oracle but no way to apply a
        // valid receipt against it.
        if (empty($remittanceBankAccountNumber)) {
            throw new \RuntimeException("remittanceBankAccountNumber is required for a real push [{$invoiceNo}] — pass Market99's actual NEFT collection bank account number to syncB2bSaleBill()/pushFullB2bBill().");
        }


        DB::connection('sqlsrv')->table('oracle_ar_invoices')->updateOrInsert(
            ['pos_invoice_no' => $invoiceNo],
            [
                'customer_account_number' => $party->party_number,
                'status'                  => 'PENDING',
                'updated_at'              => now(),
            ]
        );

        try {
            // STEP 6: Push to Oracle
            $response = $this->api->callRest('ORACLE_AR_INVOICE', $body);

            if (!$response->successful()) {
                throw new \RuntimeException("Oracle AR Invoice creation failed [{$response->status()}]: " . $response->body());
            }

            $data = $response->json();

            Log::info("Oracle AR Invoice raw response [syncB2bSaleBill :: {$invoiceNo}]", ['data' => $data]);

            $oracleInvoiceId = $data['CustomerTransactionId'] ?? null;
            $transactionNo   = $data['TransactionNumber'] ?? $invoiceNo;

            // STEP 7: Update oracle_ar_invoices
            DB::connection('sqlsrv')->table('oracle_ar_invoices')
                ->where('pos_invoice_no', $invoiceNo)
                ->update([
                    'oracle_invoice_id'  => $oracleInvoiceId,
                    'transaction_number' => $transactionNo,
                    'status'             => 'SYNCED',
                    'updated_at'         => now(),
                ]);

            // STEP 8: Update sl_head — response and sync status
            DB::connection('sqlsrv')->table('sl_head20262027')
                ->where('invoice_no', $invoiceNo)
                ->update([
                    'erp_invoice_no'       => $oracleInvoiceId,
                    'erp_bill_status'      => self::ERP_BILL_STATUS_SUCCESS,
                    'erp_bill_message'     => 'Oracle AR Invoice created successfully',
                    'sale_bill_response'   => json_encode($data),
                    'oracle_sync_status'   => self::ORACLE_SYNC_STATUS_SUCCESS,
                    'oracle_last_sync_at'  => now(),
                    'bill_synced_at'       => now(),
                    'updated_at'           => now(),
                ]);

            // STEP 9: Apply receipt against the invoice just created
            // Uses sl_head20262027.total_amount as the receipt amount
            // CustomerAccountNumber must match BillToCustomerNumber (party_number) sent in the invoice.
            $receiptResult = $this->applyReceipt(
                (string) $oracleInvoiceId,
                (string) $transactionNo,
                (float) ($head->total_amount ?? 0),
                $transactionDate,
                $party->organization_name,
                $party->party_number,
                $remittanceBankAccountNumber
            );

            DB::connection('sqlsrv')->table('sl_head20262027')
                ->where('invoice_no', $invoiceNo)
                ->update([
                    'receipt_response' => $receiptResult['raw_response'] ?? null,
                    'updated_at'       => now(),
                ]);

            return [
                'invoice_id'     => $oracleInvoiceId,
                'transaction_no' => $transactionNo,
                'receipt'        => $receiptResult,
            ];

        } catch (\Throwable $e) {
            // Failure: save the error in both oracle_ar_invoices and sl_head
            DB::connection('sqlsrv')->table('oracle_ar_invoices')
                ->where('pos_invoice_no', $invoiceNo)
                ->update(['status' => 'FAILED', 'last_error' => $e->getMessage(), 'updated_at' => now()]);

            DB::connection('sqlsrv')->table('sl_head20262027')
                ->where('invoice_no', $invoiceNo)
                ->update([
                    'erp_bill_status'     => self::ERP_BILL_STATUS_FAILED,
                    'erp_bill_message'    => mb_substr($e->getMessage(), 0, 500),
                    'oracle_sync_status'  => self::ORACLE_SYNC_STATUS_FAILED,
                    'oracle_last_sync_at' => now(),
                    'updated_at'          => now(),
                ]);

            Log::error("syncB2bSaleBill failed [{$invoiceNo}]: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Builds the receivablesInvoiceLineTaxLines array for one sl_transaction row.
     * A tax segment is only added if its amount is > 0 — matches the sample payload
     * pattern (only SGST + CGST present for intra-state, IGST for inter-state).
     *
     * UPDATED (24-Aug-2026): sl_transaction20262027 has NO separate sgst_rate/cgst_rate/
     * igst_rate columns — only a combined `tax_percent` column. Rate is derived as:
     *   - SGST / CGST: tax_percent / 2  (confirmed from sample row: tax_percent=5.00,
     *     sgst_amount=cgst_amount=0.24 each → matches half-half split)
     *   - IGST: full tax_percent (inter-state, no SGST/CGST split)
     */
    protected function buildTaxLines(object $item): array
    {
        $taxLines = [];
        $taxPercent = (float) ($item->tax_percent ?? 0);

        $segments = [
            'SGST' => ['amount' => $item->sgst_amount ?? 0, 'rate' => $taxPercent / 2],
            'CGST' => ['amount' => $item->cgst_amount ?? 0, 'rate' => $taxPercent / 2],
            'IGST' => ['amount' => $item->igst_amount ?? 0, 'rate' => $taxPercent],
        ];

        foreach ($segments as $taxType => $seg) {
            if ((float) $seg['amount'] <= 0) {
                continue;
            }

            $ratePart = rtrim(rtrim(number_format((float) $seg['rate'], 2), '0'), '.');

            $taxLines[] = [
                'TaxRegimeCode'         => 'INDIA GST',
                'Tax'                   => $taxType,
                'TaxStatusCode'         => 'STANDARD',
                'TaxJurisdictionCode'   => $taxType,
                'TaxRateCode'           => "{$taxType}_{$ratePart}%",
                'TaxRate'               => (float) $seg['rate'],
                'TaxAmount'             => (float) $seg['amount'],
                'TaxInclusiveIndicator' => 'Yes',
            ];
        }

        return $taxLines;
    }


    /**
     * Orchestrates the full receipt flow against a Customer Transaction (AR
     * Invoice) in Oracle — this is a TWO-STEP process (confirmed by Oracle
     * team, 11-Sep-2026): a single combined "createAndApplyReceipt" SOAP
     * operation does NOT exist on this Oracle instance (was returning
     * "Unknown method"). The correct flow is:
     *
     *   STEP 1 (REST): create a standalone AR Receipt — POST /standardReceipts
     *   STEP 2 (SOAP): apply that receipt to the invoice — processApplyReceipt
     *                  on StandardReceiptService (NOT createAndApplyReceipt)
     *
     * @param string $customerTrxId       Oracle's CustomerTrxId — this is the
     *                                      CustomerTransactionId from the AR
     *                                      Invoice creation response (NOT a
     *                                      field literally called "InvoiceId").
     * @param string $transactionNumber   The invoice's TransactionNumber (used
     *                                      only to derive a ReceiptNumber).
     * @param float  $amount              Amount to create + apply (should match
     *                                      invoice amount).
     * @param string $transactionDate     Invoice transaction date (Y-m-d) — used
     *                                      as ReceiptDate/AccountingDate/ApplicationDate/GlDate.
     * @param string $customerName        Kept for signature compatibility / logging —
     *                                      not sent to Oracle in either call (neither
     *                                      the receipt-create nor the apply payload
     *                                      Oracle gave us includes a customer name field).
     * @param string $customerAccountNumber  Oracle customer account number (party_number) —
     *                                         must match BillToCustomerNumber sent in the
     *                                         invoice payload.
     * @param string $remittanceBankAccountNumber  Market99's NEFT collection bank account
     *                                               number that receipts are recorded against.
     *                                               REQUIRED — there is no default; Oracle's
     *                                               own sample value (52505141635) was their
     *                                               demo data, not a real M99 account, so it
     *                                               must be supplied explicitly by the caller.
     */
    public function applyReceipt(
        string $customerTrxId,
        string $transactionNumber,
        float $amount,
        string $transactionDate,
        string $customerName,
        string $customerAccountNumber,
        string $remittanceBankAccountNumber
    ): array {
        $receiptNumber = 'RCPT_' . $transactionNumber;

        // STEP 1: Create the standalone AR Receipt (REST)
        $creationResult = $this->createReceipt(
            $receiptNumber,
            $customerAccountNumber,
            $amount,
            $transactionDate,
            $remittanceBankAccountNumber
        );

        // STEP 2: Apply that receipt against the invoice (SOAP)
        $applicationResult = $this->applyReceiptToInvoice(
            $receiptNumber,
            $customerAccountNumber,
            $customerTrxId,
            $amount,
            $transactionDate,
            $transactionDate // GlDate — same as ApplicationDate, matching Oracle's sample payload
        );

        return [
            'receipt_number'      => $receiptNumber,
            'receipt_creation'    => $creationResult,
            'receipt_application' => $applicationResult,
            'raw_response'        => $applicationResult['raw_response'] ?? null, // kept for callers still reading this key
        ];
    }

    /**
     * Builds the REST body for Step 1 (standalone AR Receipt creation).
     * Split out so it can be reused for dry-run previews without hitting Oracle.
     */
    protected function buildReceiptCreatePayload(
        string $receiptNumber,
        string $customerAccountNumber,
        float $amount,
        string $receiptDate,
        string $remittanceBankAccountNumber
    ): array {
        return [
            'BusinessUnit'                 => 'M99 BU',
            'ReceiptMethod'                => 'NEFT Collection',
            'ReceiptNumber'                => $receiptNumber,
            'ReceiptDate'                  => $receiptDate,
            'AccountingDate'               => $receiptDate,
            'Currency'                     => 'INR',
            'Amount'                       => $amount,
            'CustomerAccountNumber'        => $customerAccountNumber,
            'RemittanceBankAccountNumber'  => $remittanceBankAccountNumber,
        ];
    }

    /**
     * STEP 1 — Creates a standalone AR Receipt in Oracle (REST).
     * Config: ORACLE_AR_RECEIPT_CREATE → POST /fscmRestApi/resources/11.13.18.05/standardReceipts
     */
    protected function createReceipt(
        string $receiptNumber,
        string $customerAccountNumber,
        float $amount,
        string $receiptDate,
        string $remittanceBankAccountNumber
    ): array {
        $body = $this->buildReceiptCreatePayload($receiptNumber, $customerAccountNumber, $amount, $receiptDate, $remittanceBankAccountNumber);

        Log::info("Oracle REST Request [ORACLE_AR_RECEIPT_CREATE :: createReceipt]", ['body' => $body]);

        $response = $this->api->callRest('ORACLE_AR_RECEIPT_CREATE', $body);

        Log::info("Oracle REST Response [ORACLE_AR_RECEIPT_CREATE :: createReceipt]", [
            'status' => $response->status(),
            'body'   => $response->json() ?? $response->body(),
        ]);

        if (!$response->successful()) {
            throw new \RuntimeException("Oracle AR Receipt creation failed [{$response->status()}]: " . $response->body());
        }

        return $response->json() ?? [];
    }

    /**
     * Builds the Step 2 SOAP XML — processApplyReceipt on StandardReceiptService.
     * Split out so it can be logged in dry-run mode without calling Oracle.
     *
     * NOTE (confirmed by Oracle, 11-Sep-2026): the operation is
     * "processApplyReceipt", NOT "createAndApplyReceipt" — the previous XML
     * used the wrong operation name AND the wrong namespace
     * (createAndApplyReceiptService instead of standardReceiptService), which
     * is why Oracle returned faultstring "Unknown method".
     */
    protected function buildApplyReceiptXml(
        string $receiptNumber,
        string $customerAccountNumber,
        string $customerTrxId,
        float $amountApplied,
        string $applicationDate,
        string $glDate
    ): string {
        return <<<XML
<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"
   xmlns:typ="http://xmlns.oracle.com/apps/financials/receivables/receipts/shared/standardReceiptService/commonService/types/"
   xmlns:com="http://xmlns.oracle.com/apps/financials/receivables/receipts/shared/standardReceiptService/commonService/"
   xmlns:typ1="http://xmlns.oracle.com/adf/svc/types/">
   <soapenv:Header/>
   <soapenv:Body>
      <typ:processApplyReceipt>
         <typ:changeOperation>Apply</typ:changeOperation>
         <typ:applyReceipt>
            <com:BusinessUnit>M99 BU</com:BusinessUnit>
            <com:CustomerAccountNumber>{$customerAccountNumber}</com:CustomerAccountNumber>
            <com:CustomerTrxId>{$customerTrxId}</com:CustomerTrxId>
            <com:AmountApplied>{$amountApplied}</com:AmountApplied>
            <com:ApplicationDate>{$applicationDate}</com:ApplicationDate>
            <com:GlDate>{$glDate}</com:GlDate>
         </typ:applyReceipt>
         <typ:processControl>
            <typ1:returnMode>Full</typ1:returnMode>
            <typ1:exceptionReturnMode>Full</typ1:exceptionReturnMode>
         </typ:processControl>
      </typ:processApplyReceipt>
   </soapenv:Body>
</soapenv:Envelope>
XML;
    }

    /**
     * STEP 2 — Applies an already-created receipt against an invoice (SOAP).
     * Config: ORACLE_STANDARD_RECEIPT → POST /fscmService/StandardReceiptService?WSDL
     */
    protected function applyReceiptToInvoice(
        string $receiptNumber,
        string $customerAccountNumber,
        string $customerTrxId,
        float $amountApplied,
        string $applicationDate,
        string $glDate
    ): array {
        $xml = $this->buildApplyReceiptXml($receiptNumber, $customerAccountNumber, $customerTrxId, $amountApplied, $applicationDate, $glDate);

        $xmlResponse = $this->api->callSoap('ORACLE_STANDARD_RECEIPT', $xml, 'processApplyReceipt');

        return [
            'raw_response' => $xmlResponse->asXML(),
        ];
    }

    public function testDirectStockReductionPush(): array
    {
        $body = [

            'transactionLines' => [[
                'OrganizationId'           => '300000003881450',
                'Item'                     => '887961751062',
                'Subinventory'             => 'STORES',
                'TransactionType'          => 'Miscellaneous issue',
                'TransactionUnitOfMeasure' => 'Each',
                'TransactionQuantity'      => -20,
                'TransactionDate'          => '2026-08-18',
                'Locator'                  => '01-BK-AB-AA2U',
                'lotItemLots' => [[
                    'LotNumber'           => 'LOT_TEST_1',
                    'TransactionQuantity' => 20,
                ]],
                'transactionLinesDFF' => [[
                    'posTransactionNumber' => 'INV-2024-00123',
                ]],
            ]],
        ];

        Log::info("Oracle REST Request [ORACLE_INVENTORY_TXN :: testDirectStockReductionPush]", ['body' => $body]);

        $response = $this->api->callRest('ORACLE_INVENTORY_TXN', $body);

        Log::info("Oracle REST Response [ORACLE_INVENTORY_TXN :: testDirectStockReductionPush]", [
            'status' => $response->status(),
            'body'   => $response->json() ?? $response->body(),
        ]);

        if (!$response->successful()) {
            throw new \RuntimeException("Oracle stock reduction test push failed [{$response->status()}]: " . $response->body());
        }

        return $response->json();
    }

    // ================================================================
    // REAL STOCK REDUCTION PUSH (using live onhand data, not dummy values)
    // ================================================================

    /**
     * Fetches on-hand inventory rows (Subinventory, Locator, Lot Number, UOM,
     * quantity) for every item in a given Oracle Inventory Organization, from
     * the M99_ITEM_ONHAN_INVEN_GREAT_ZERO OIC integration flow.
     *
     * NOTE: uses a placeholder config key 'ORACLE_OIC_ONHAND_INVENTORY' — this
     * is a different integration (OIC flow, not fscmRestApi/crmRestApi), so it
     * almost certainly needs its own base_url/credentials entry. Confirm the
     * actual config key and auth mechanism (Basic Auth assumed here) before use.
     */
    protected function getOnhandInventory(string $organizationCode): array
    {
        $config = $this->api->getConfig('ORACLE_OIC_ONHAND_INVENTORY');
        $url = rtrim($config->base_url, '/') . '/ic/api/integration/v1/flows/rest/M99_ITEM_ONHAN_INVEN_GREAT_ZERO/1.0/temp';

        Log::info("OIC REST Request [ORACLE_OIC_ONHAND_INVENTORY :: getOnhandInventory]", [
            'url' => $url,
            'p_org_name' => $organizationCode,
        ]);

        $response = Http::withBasicAuth($config->username, $config->password)->get($url, [
            'p_org_name' => $organizationCode,
        ]);

        Log::info("OIC REST Response [ORACLE_OIC_ONHAND_INVENTORY :: getOnhandInventory]", [
            'status' => $response->status(),
            'body'   => $response->json() ?? $response->body(),
        ]);

        if (!$response->successful()) {
            throw new \RuntimeException("Onhand inventory lookup failed for org [{$organizationCode}] [{$response->status()}]: " . $response->body());
        }

        return $response->json() ?? [];
    }

    /**
     * Finds the onhand inventory row for a specific item within an org's onhand
     * list (from getOnhandInventory()), matched by ITEM_NUMBER.
     */
    protected function findOnhandItem(array $onhandRows, string $itemCode): ?array
    {
        foreach ($onhandRows as $row) {
            if ((string) ($row['ITEM_NUMBER'] ?? '') === $itemCode
                && (string) ($row['SUBINVENTORY_CODE'] ?? '') === self::TARGET_SUBINVENTORY_CODE) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Pushes a real stock-reduction (Miscellaneous issue) transaction to Oracle
     * Inventory for a set of sold items — replaces the hardcoded dummy values in
     * testDirectStockReductionPush() with live Subinventory/Locator/LotNumber/UOM
     * fetched per item from the M99_ITEM_ONHAN_INVEN_GREAT_ZERO OIC flow.
     *
     * @param string $organizationId    Oracle numeric InventoryOrganizationId (e.g. '300000003881450').
     *                                     TODO: confirm the source for this — the OIC onhand response
     *                                     only gives ORGANIZATION_CODE (e.g. 'HYDFSM'), not the numeric
     *                                     id Oracle's inventory transaction REST resource expects.
     * @param string $organizationCode  Org code used to query onhand inventory (e.g. 'HYDFSM'/'CCMROH')
     * @param array  $items             [['item_code' => ..., 'qty' => ...], ...] — qty as positive numbers
     * @param string $transactionDate   Y-m-d
     * @param string $posTransactionNumber  Invoice number / reference for transactionLinesDFF
     * @param bool   $dryRun            If true, only logs the built payload — does NOT call Oracle
     */
    public function pushStockReduction(
        string $organizationId,
        string $organizationCode,
        array $items,
        string $transactionDate,
        string $posTransactionNumber,
        bool $dryRun = false
    ): array {
        $onhandRows = $this->getOnhandInventory($organizationCode);

        $transactionLines = [];

        foreach ($items as $item) {
            $itemCode = (string) $item['item_code'];
            $qty      = (float) $item['qty'];

            $onhand = $this->findOnhandItem($onhandRows, $itemCode);

            if (!$onhand) {
                Log::warning("No onhand inventory record found for item [{$itemCode}] in org [{$organizationCode}] — skipping stock reduction for this line.");
                continue;
            }

            $transactionLines[] = [
                'OrganizationId'           => (int) $organizationId,
                'Item'                     => $itemCode,
                'Subinventory'             => $onhand['SUBINVENTORY_CODE'] ?? 'STORES',
                'TransactionType'          => 'Miscellaneous issue',
                'TransactionUnitOfMeasure' => 'Each' ?? 'Each',
                'TransactionQuantity'      => -abs($qty),
                'TransactionDate'          => $transactionDate,
                'Locator'                  => $onhand['LOCATOR'] ?? null,
                'lotItemLots' => [[
                    'LotNumber'           => $onhand['LOT_NUMBER'] ?? null,
                    'TransactionQuantity' => abs($qty),
                ]],
                'transactionLinesDFF' => [[
                    'posTransactionNumber' => $posTransactionNumber,
                ]],
            ];
        }

        if (empty($transactionLines)) {
            throw new \RuntimeException("No matching onhand inventory found for any item — nothing to push for org [{$organizationCode}], invoice [{$posTransactionNumber}].");
        }

        $body = ['transactionLines' => $transactionLines];

        // DRY RUN: log the built payload and return — no Oracle call
        if ($dryRun) {
            Log::info("[DRY-RUN] Oracle Inventory stock reduction payload [{$posTransactionNumber}]", ['body' => $body]);

            return [
                'dry_run' => true,
                'payload' => $body,
            ];
        }

        Log::info("Oracle REST Request [ORACLE_INVENTORY_TXN :: pushStockReduction]", ['body' => $body]);

        $response = $this->api->callRest('ORACLE_INVENTORY_TXN', $body);

        Log::info("Oracle REST Response [ORACLE_INVENTORY_TXN :: pushStockReduction]", [
            'status' => $response->status(),
            'body'   => $response->json() ?? $response->body(),
        ]);

        if (!$response->successful()) {
            throw new \RuntimeException("Oracle stock reduction push failed [{$response->status()}]: " . $response->body());
        }

        return $response->json();
    }

    // ================================================================
    // FULL B2B BILL PUSH ORCHESTRATOR
    // Chains: AR Invoice + Receipt (syncB2bSaleBill) → Stock Reduction
    // (pushStockReduction), reading items straight from sl_transaction20262027
    // so the caller only needs to supply invoice_no.
    // ================================================================

    /**
     * Pushes a complete B2B bill to Oracle: AR Invoice creation, Receipt
     * application, and Inventory Stock Reduction — in that order.
     *
     * IMPORTANT: Stock Reduction only runs if the AR Invoice + Receipt step
     * succeeds (syncB2bSaleBill throws on failure and this method does not
     * catch it — the exception propagates to the caller). This intentionally
     * avoids reducing stock for a bill that never got created in Oracle AR.
     *
     * @param string      $invoiceNo         invoice_no from sl_head20262027
     * @param string      $organizationId    Numeric Oracle InventoryOrganizationId (e.g. '300000003881450').
     *                                          REQUIRED — no lookup exists yet to derive this from
     *                                          $organizationCode; the OIC onhand response only returns
     *                                          ORGANIZATION_CODE, not the numeric id. Confirm and pass it in.
     * @param string      $organizationCode  Org code for the onhand inventory lookup — defaults to 'CCMROH'
     * @param bool        $dryRun            If true, both syncB2bSaleBill() and pushStockReduction() run in
     *                                          dry-run mode — payloads are logged, nothing is pushed to
     *                                          Oracle and no DB rows are touched.
     * @param string|null $remittanceBankAccountNumber  Market99's NEFT collection bank account number —
     *                                                     REQUIRED for a real (non-dry-run) push. See
     *                                                     syncB2bSaleBill() / applyReceipt() for details.
     */
    public function pushFullB2bBill(
        string $invoiceNo,
        string $organizationId,
        string $organizationCode = 'CCMROH',
        bool $dryRun = false,
        ?string $remittanceBankAccountNumber = null
    ): array {
        // STEP 1: AR Invoice + Receipt
        $arResult = $this->syncB2bSaleBill($invoiceNo, $dryRun, $remittanceBankAccountNumber);

        // STEP 2: Pull items + transaction date for stock reduction directly
        // from the same source tables syncB2bSaleBill() reads from.
        $head = DB::connection('sqlsrv')->table('sl_head20262027')
            ->where('invoice_no', $invoiceNo)
            ->first();

        if (!$head) {
            throw new \RuntimeException("Invoice {$invoiceNo} not found in sl_head20262027.");
        }

        $items = DB::connection('sqlsrv')->table('sl_transaction20262027')
            ->where('invoice_no', $invoiceNo)
            ->get()
            ->map(fn ($row) => [
                'item_code' => $row->item_code,
                'qty'       => (float) $row->qty,
            ])
            ->all();

        if (empty($items)) {
            throw new \RuntimeException("No line items found in sl_transaction20262027 for invoice {$invoiceNo}.");
        }

        $transactionDate = substr($head->pos_bill_saved_at, 0, 10);

        // STEP 3: Stock Reduction
        $stockResult = $this->pushStockReduction(
            $organizationId,
            $organizationCode,
            $items,
            $transactionDate,
            $invoiceNo,
            $dryRun
        );

        return [
            'dry_run'         => $dryRun,
            'invoice_no'      => $invoiceNo,
            'invoice'         => $arResult,
            'stock_reduction' => $stockResult,
        ];
    }
}