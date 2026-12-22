<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Collection;

class OracleArSyncService
{
    protected const CONNECTION   = 'sqlsrv';
    protected const HEADER_TABLE = 'Central_Sale_Sync_AR_Header';
    protected const LINE_TABLE   = 'Central_Sale_Sync_AR_Line';

    protected const TYPE_SALE   = 'Store Sales POS NEW';
    protected const TYPE_RETURN = 'POS Credit Memo';

    /**
     * storeCode -> {OrganizationId, OrganizationCode, OrganizationName}
     * Cached statically so multiple sync() calls (e.g. looping over
     * all branches in oracle-ar:auto-sync) only hit the Oracle API once.
     */
    protected static ?array $orgCache = null;

    /**
     * "{Tax}|{Percent}" -> Tax_Rate_Code, cached from Tax_Rate_Code_Master.
     */
    protected static ?array $taxCodeCache = null;

    public function __construct(protected SaleReportSyncService $sourceService)
    {
    }

    /**
     * TWO Header rows per Branch_Code + date — one for sales
     * ('Store Sales POS NEW'), one for returns ('POS Credit Memo')
     * — each aggregating only its own vouchers. Each Line row is
     * per (LOT_NUMBER, type), linked to its matching header's
     * TRANSACTION_NUMBER/POS_LOG_ID. Quantity is always positive
     * regardless of SL/SR; all other amounts are always stored
     * positive. Reads DIRECTLY from the source MSSQL query
     * (sqlsrv2) — does NOT read from Central_Sale_Report_Sync.
     * Safe to re-run: only NEW (not-yet-synced) voucher-lines are
     * processed, and their totals are ADDED onto the existing
     * header/line rows (or created if none exist yet).
     *
     * $afterTime / $beforeTime (optional, 'HH:mm:ss') restrict to a
     * time-of-day window within $date — used for running the sync
     * twice a night (e.g. before 23:00, then 23:00-23:50).
     *
     * @return array{headers: string, lines: int}
     */
    /**
     * Fetches ALL inventory organizations from Oracle (paginated),
     * caches them keyed by storeCode, and returns the org info for
     * the given branch code — or null if no org has that storeCode.
     */
    protected function getOrganizationByStoreCode(string $branchCode): ?array
    {
        if (self::$orgCache === null) {
            self::$orgCache = [];

            $config = DB::connection(self::CONNECTION)
                ->table('api_configs')
                ->where('api_code', 'inventory_organizations_lookup')
                ->where('is_active', 1)
                ->first();

            if (!$config) {
                return null;
            }

            $url = rtrim($config->base_url, '/') . $config->endpoint_path;
            $baseParams = $config->default_query_params
                ? json_decode($config->default_query_params, true)
                : [];

            // Oracle expects literal "true"/"false" strings in the
            // query string — PHP booleans get sent as 1/0 otherwise.
            foreach ($baseParams as $key => $value) {
                if (is_bool($value)) {
                    $baseParams[$key] = $value ? 'true' : 'false';
                }
            }

            $offset = 0;
            $limit  = 500;

            do {
                $response = Http::withBasicAuth($config->username, $config->password)
                    ->acceptJson()
                    ->timeout($config->timeout_seconds ?: 60)
                    ->get($url, array_merge($baseParams, [
                        'limit'  => $limit,
                        'offset' => $offset,
                    ]));

                $data  = $response->json();
                $items = $data['items'] ?? [];

                foreach ($items as $item) {
                    $storeCode = $item['invOrgParameters'][0]['organizationParameterDFF'][0]['storeCode'] ?? null;

                    if ($storeCode !== null && $storeCode !== '') {
                        self::$orgCache[(string) $storeCode] = [
                            'OrganizationId'   => $item['OrganizationId'] ?? null,
                            'OrganizationCode' => $item['OrganizationCode'] ?? null,
                            'OrganizationName' => $item['OrganizationName'] ?? null,
                        ];
                    }
                }

                $hasMore = $data['hasMore'] ?? false;
                $offset += $limit;
            } while ($hasMore);
        }

        return self::$orgCache[$branchCode] ?? null;
    }

    /**
     * Looks up the exact Tax_Rate_Code from Tax_Rate_Code_Master for
     * a given tax type (CGST/SGST/IGST) and percentage — e.g.
     * ('CGST', 9.0) -> 'CGST_9', ('CGST', 2.5) -> 'CGST_2.5%'.
     * Returns null if no matching row exists.
     */
    protected function getTaxRateCode(string $taxType, float $percent): ?string
    {
        if (self::$taxCodeCache === null) {
            self::$taxCodeCache = [];

            $rows = DB::connection(self::CONNECTION)->table('Tax_Rate_Code_Master')->get();

            foreach ($rows as $row) {
                $key = strtoupper($row->Tax) . '|' . rtrim(rtrim(number_format((float) $row->Rate_Percent, 2), '0'), '.');
                self::$taxCodeCache[$key] = $row->Tax_Rate_Code;
            }
        }

        $key = strtoupper($taxType) . '|' . rtrim(rtrim(number_format($percent, 2), '0'), '.');

        return self::$taxCodeCache[$key] ?? null;
    }

    public function sync(string $branchCode, string $date, ?string $afterTime = null, ?string $beforeTime = null): array
    {
        $sourceRows = new Collection($this->sourceService->fetchRows($branchCode, $date, $afterTime, $beforeTime));

        if ($sourceRows->isEmpty()) {
            return ['headers' => 'none', 'lines' => 0];
        }

        // Skip voucher-lines already synced (Vouch_Code + Item_Det_Code
        // + Lot_Code) — tracked separately since lines are aggregated.
        $alreadySynced = DB::connection(self::CONNECTION)
            ->table(self::LINE_TABLE . '_Processed')
            ->where('Branch_Code', $branchCode)
            ->get(['Vouch_Code', 'Item_Det_Code', 'Lot_Code'])
            ->map(fn ($r) => $r->Vouch_Code . '|' . $r->Item_Det_Code . '|' . $r->Lot_Code)
            ->flip();

        $newRows = $sourceRows->reject(
            fn ($row) => $alreadySynced->has($row->Vouch_Code . '|' . $row->Item_Det_Code . '|' . $row->Lot_Code)
        );

        if ($newRows->isEmpty()) {
            return ['headers' => 'no new data', 'lines' => 0];
        }

        // Item_Number -> Category_Code lookup, from Category_Mst.
        $categoryMap = DB::connection(self::CONNECTION)
            ->table('Category_Mst')
            ->pluck('Category_Code', 'Item_Number');

        // Precompute Round2/RoundOff PER SOURCE ROW (finest available
        // granularity) — abs(sum) is not grouping-invariant, but
        // sum(abs-per-row) IS, so Header (grouped by voucher) and
        // Line (grouped by item+lot+rate) sums are guaranteed to
        // agree no matter how the rows are later grouped.
        $newRows = $newRows->map(function ($row) {
            $rowTax2Abs = abs((float) $row->Tot_Tax2_Amt);
            $rowSgstAbs = abs((float) $row->Tot_SGSTAmt);
            $rowCgstAbs = abs((float) $row->Tot_CGSTAmt);
            $row->RowRound2   = round($rowTax2Abs - ($rowSgstAbs + $rowCgstAbs), 2);
            $row->RowRoundOff = round((float) $row->Tot_Round_Amt - $row->RowRound2, 2);
            return $row;
        });

        $branchName = $newRows->first()->Branch_Name;
        $orgInfo    = $this->getOrganizationByStoreCode($branchCode);

        // ── Header aggregation, split by type (SL vs SR) ───────────
        $byVoucher = $newRows->groupBy('Vouch_Code');

        $delta = [
            self::TYPE_SALE   => ['cash' => 0, 'card' => 0, 'amount' => 0, 'roundOff' => 0, 'srAmount' => 0, 'tax3' => 0],
            self::TYPE_RETURN => ['cash' => 0, 'card' => 0, 'amount' => 0, 'roundOff' => 0, 'srAmount' => 0, 'tax3' => 0],
        ];

        foreach ($byVoucher as $vouchCode => $lines) {
            $first = $lines->first();
            $isReturn = strtoupper((string) $first->Sale_Or_Sr) === 'SR';
            $type = $isReturn ? self::TYPE_RETURN : self::TYPE_SALE;

            // Split by each LINE's own Sale_Or_Sr (not the voucher's
            // first line) — guarantees SR amounts never get added
            // into the SL header's AMOUNT, even for a voucher that
            // happens to mix SL and SR lines.
            $slAmount = $lines->filter(fn ($l) => strtoupper((string) $l->Sale_Or_Sr) !== 'SR')->sum('Calc_Net_Amt');
            $srAmount = $lines->filter(fn ($l) => strtoupper((string) $l->Sale_Or_Sr) === 'SR')->sum('Calc_Net_Amt');

            $delta[self::TYPE_SALE]['amount']   += $slAmount;
            $delta[self::TYPE_RETURN]['amount'] -= abs($srAmount); // SR header amount negative

            // Cash/Card/Round-off are voucher-level fields —
            // attribute to the voucher's dominant type (first line).
            $delta[$type]['cash']     += (float) $first->Cash_Amount;
            $delta[$type]['card']     += (float) $first->CC_Amount;
            $delta[$type]['roundOff'] += round($lines->sum('RowRoundOff'), 2);
            $delta[$type]['srAmount'] += (float) $first->SR_Amount;
            $delta[$type]['tax3']     += round($lines->sum('RowRound2'), 2);
        }

        $dateStr = date('dmy', strtotime($date));

        // Resolve/create a header per type actually present in this batch.
        $headerRefs = [];

        foreach ([self::TYPE_SALE, self::TYPE_RETURN] as $type) {
            if ($delta[$type]['cash'] == 0 && $delta[$type]['card'] == 0 && $delta[$type]['amount'] == 0) {
                continue; // nothing of this type in this batch
            }

            $existingHeader = DB::connection(self::CONNECTION)
                ->table(self::HEADER_TABLE)
                ->where('Branch_Code', $branchCode)
                ->whereDate('TRANSACTION_DATE', $date)
                ->where('TRANSACTION_TYPE', $type)
                ->first();

            if ($existingHeader) {
                $transactionNumber = $existingHeader->TRANSACTION_NUMBER;
                $posLogId           = $existingHeader->POS_LOG_ID;

                DB::connection(self::CONNECTION)
                    ->table(self::HEADER_TABLE)
                    ->where('Id', $existingHeader->Id)
                    ->update([
                        'CASH_RECEIVED' => DB::raw('CASH_RECEIVED + ' . $delta[$type]['cash']),
                        'CARD_RECEIVED' => DB::raw('CARD_RECEIVED + ' . $delta[$type]['card']),
                        'AMOUNT'        => DB::raw('AMOUNT + (' . $delta[$type]['amount'] . ')'),
                        'REFUND_AMOUNT' => $type === self::TYPE_RETURN
                            ? DB::raw('REFUND_AMOUNT') // stays 0 for SR
                            : DB::raw('REFUND_AMOUNT + ' . $delta[$type]['srAmount']), // SL gets SR_Amount
                        'ROUND_OFF_AMOUNT' => DB::raw('ROUND_OFF_AMOUNT + ' . $delta[$type]['roundOff']),
                        'SR_AMOUNT'         => DB::raw('SR_AMOUNT + ' . $delta[$type]['srAmount']),
                        'ROUND_2_AMOUNT'      => DB::raw('ROUND_2_AMOUNT + ' . $delta[$type]['tax3']),
                    ]);
            } else {
                // Sequence is independent per type (SL and SR each
                // start their own numbering at 01 for this branch+date).
                $nextSeq = (int) DB::connection(self::CONNECTION)
                    ->table(self::HEADER_TABLE)
                    ->where('Branch_Code', $branchCode)
                    ->whereDate('TRANSACTION_DATE', $date)
                    ->where('TRANSACTION_TYPE', $type)
                    ->max('Seq_No');
                $nextSeq++;
                $seqPadded = str_pad((string) $nextSeq, 2, '0', STR_PAD_LEFT);

                $typePrefix = $type === self::TYPE_RETURN ? 'SR' : 'SL';

                $transactionNumber = "M{$typePrefix}_T_{$branchCode}_{$dateStr}_{$seqPadded}";
                $posLogId           = "L{$typePrefix}_{$branchCode}_{$dateStr}_{$seqPadded}";

                DB::connection(self::CONNECTION)->table(self::HEADER_TABLE)->insert([
                    'BUSINESS_UNIT'           => 'M99 BU',
                    'TRANSACTION_SOURCE'      => 'POS_Store',
                    'TRANSACTION_TYPE'        => $type,
                    'BILL_TO_CUSTOMER_NUMBER' => $branchCode,
                    'TRANSACTION_DATE'        => $date,
                    'INVOICE_CURRENCY_CODE'   => 'INR',
                    'ACCOUNTING_DATE'         => $date,
                    'BILL_TO_SITE'            => $branchCode,
                    'PAYMENT_TERMS'           => $type === self::TYPE_RETURN ? null : 'IMMEDIATE',
                    'TRANSACTION_NUMBER'      => $transactionNumber,
                    'UPI_RECEIVED'            => 0,
                    'CASH_RECEIVED'           => $delta[$type]['cash'],
                    'CARD_RECEIVED'           => $delta[$type]['card'],
                    'POS_LOG_ID'              => $posLogId,
                    'INVOICE_CREATED'         => null,
                    'INVOICE_DEPLETED'        => null,
                    'ERROR_MESSAGE'           => null,
                    'REFUND_AMOUNT'           => $type === self::TYPE_RETURN ? 0 : $delta[$type]['srAmount'],
                    'ROUND_OFF_AMOUNT'        => $delta[$type]['roundOff'],
                    'SR_AMOUNT'               => $delta[$type]['srAmount'],
                    'ROUND_2_AMOUNT'            => $delta[$type]['tax3'],
                    'ORGANIZATION_NAME'       => $orgInfo['OrganizationName'] ?? $branchName,
                    'ORGANIZATION_ID'         => $orgInfo['OrganizationId']   ?? null,
                    'ORGANIZATION_CODE'       => $orgInfo['OrganizationCode'] ?? null,
                    'AMOUNT'                  => $delta[$type]['amount'],
                    'REMAINING_AMOUNT'        => null,
                    'SETTALED_FLAG'           => null,
                    'CREATED_AT'              => now(),
                    'Branch_Code'             => $branchCode,
                    'Seq_No'                  => $nextSeq,
                ]);
            }

            $headerRefs[$type] = [
                'transactionNumber' => $transactionNumber,
                'posLogId'          => $posLogId,
            ];
        }

        // ── Line aggregation (per item + lot + rate + type, summed
        //    across vouchers of the SAME item+lot+rate+type —
        //    linked to the matching header) ─────────────────────
        $byItemLot = $newRows->groupBy(
            fn ($row) => $row->Item_Det_Code . '|' . $row->Lot_Code . '|' . $row->Rate1
        );

        $linesAffected = 0;

        foreach ($byItemLot as $key => $itemLotGroup) {
            // Outer group is Item+Lot+Rate only (per instruction).
            // Split by Sale_Or_Sr here so SL and SR — if both exist
            // for this item+lot+rate — still produce separate line
            // rows instead of being merged/mis-typed together.
            $bySaleOrSr = $itemLotGroup->groupBy(fn ($row) => strtoupper((string) $row->Sale_Or_Sr));

        foreach ($bySaleOrSr as $saleOrSrKey => $group) {
            $first = $group->first();
            $isReturn = strtoupper((string) $first->Sale_Or_Sr) === 'SR';
            $type = $isReturn ? self::TYPE_RETURN : self::TYPE_SALE;

            $ref = $headerRefs[$type];
            $transactionNumber = $ref['transactionNumber'];
            $posLogId           = $ref['posLogId'];

            $lotNumberValue = $first->Lot_Code;

            // Quantity: positive in SL, negative in SR.
            $rawQty = $group->sum('Tot_Qty');

            if ($isReturn) {
                $deltaQty = -abs($rawQty); // SR
            } else {
                $deltaQty = abs($rawQty);  // SL
            }

            // Everything else stays positive regardless of SL/SR.
            // Rate (per unit) — consistent within the group since
            // it's part of the grouping key.
            $rate = (float) $first->Rate1;
            $qtyAbs = abs($deltaQty);

            // Applicable tax % — CGST+SGST (intra-state) or IGST
            // (inter-state), taken from the source row.
            $cgstPer = (float) $first->CGST_Per;
            $sgstPer = (float) $first->SGST_Per;
            $igstPer = (float) $first->IGST_Per;
            $totalTaxPer = $cgstPer + $sgstPer + $igstPer;

            // Tax amounts come DIRECTLY from the source (sqlsrv2)
            // — already computed there (Tot_SGSTAmt/Tot_CGSTAmt/
            // Tot_IGSTAmt) — not recalculated here.
            $deltaSgstAmount = abs($group->sum('Tot_SGSTAmt'));
            $deltaCgstAmount = abs($group->sum('Tot_CGSTAmt'));
            $deltaIgstAmount = abs($group->sum('Tot_IGSTAmt'));

            // SR me tax negative karne ka logic
            $taxSign    = $isReturn ? -1 : 1;
            $signedIgst = $deltaIgstAmount * $taxSign;
            $signedCgst = $deltaCgstAmount * $taxSign;
            $signedSgst = $deltaSgstAmount * $taxSign;

            // $signedIgst = $deltaIgstAmount;
            // $signedCgst = $deltaCgstAmount;
            // $signedSgst = $deltaSgstAmount;

            $totalTax        = $deltaSgstAmount + $deltaCgstAmount + $deltaIgstAmount;
            $deltaSrAmount   = $group->sum('SR_Amount');
            $deltaTax3Amount = round($group->sum('RowRound2'), 2);
            $deltaRoundOff   = round($group->sum('RowRoundOff'), 2);

            // NET_AMOUNT is the group's Calc_Net_Amt sum, stored
            // as-is (same basis the HEADER's AMOUNT uses) —
            // independent of BSP/tax, this is what guarantees
            // SUM(Line.NET_AMOUNT) always equals Header.AMOUNT
            // exactly, since both sum the same underlying rows.
            $deltaNetAmount = abs($group->sum('Calc_Net_Amt'));

            // BASE_SALE_PRICE (per-unit) — unchanged, still derived
            // from the rate.
            if ($totalTaxPer > 0) {
                $sgstPerUnit = round(($rate / (100 + $totalTaxPer)) * $sgstPer, 2);
                $cgstPerUnit = round(($rate / (100 + $totalTaxPer)) * $cgstPer, 2);
                $igstPerUnit = round(($rate / (100 + $totalTaxPer)) * $igstPer, 2);
            } else {
                $sgstPerUnit = 0;
                $cgstPerUnit = 0;
                $igstPerUnit = 0;
            }

            $taxPerUnit = $sgstPerUnit + $cgstPerUnit + $igstPerUnit;
            $bspPerUnit = round($rate - $taxPerUnit, 2);

            // BASE_SALE_PRICE stores the PER-UNIT base price (not
            // the extended total) — needed as-is for the Oracle push.

            $deltaGlobalDisc   = $group->sum(fn ($r) => abs((float) $r->Tot_Commission_Amt + (float) $r->Tot_Scheme_U_Amt + (float) $r->Tot_Scheme_Rs));
            $deltaStoreDisc    = $group->sum(fn ($r) => abs((float) $r->Tot_SP_Commission_Amt));
            $deltaDiscountSvr  = $group->sum(fn ($r) => abs((float) $r->Tot_Adjust_Rs));

            // ORIGINAL_RATE (Rate1, unchanged) is used for matching
            // across re-runs — UNIT_SELLING_PRICE below is instead a
            // RECOMPUTED value:
            //   ((Qty*Rate) - (GLOBAL_DISCOUNT+STORE_DISCOUNT+
            //    SUPER_SAVER+DISCOUNT_SAVER+FUTURE_DISCOUNT) -
            //    (CGST_AMOUNT+SGST_AMOUNT)) / Qty
            $existingLine = DB::connection(self::CONNECTION)
                ->table(self::LINE_TABLE)
                ->where('Branch_Code', $branchCode)
                ->where('TRANSACTION_NUMBER', $transactionNumber)
                ->where('ITEM_NUMBER', $first->User_Code)
                ->where('LOT_NUMBER', $lotNumberValue)
                ->where('ORIGINAL_RATE', $rate)
                ->first();

            if ($existingLine) {
                DB::connection(self::CONNECTION)
                    ->table(self::LINE_TABLE)
                    ->where('Id', $existingLine->Id)
                    ->update([
                        'QUANTITY'     => DB::raw('QUANTITY + (' . $deltaQty . ')'),
                        'IGST_AMOUNT' => DB::raw('IGST_AMOUNT + (' . $signedIgst . ')'),
                        'CGST_AMOUNT' => DB::raw('CGST_AMOUNT + (' . $signedCgst . ')'),
                        'SGST_AMOUNT' => DB::raw('SGST_AMOUNT + (' . $signedSgst . ')'),
                        'GLOBAL_DISCOUNT' => DB::raw('GLOBAL_DISCOUNT + ' . $deltaGlobalDisc),
                        'STORE_DISCOUNT'  => DB::raw('STORE_DISCOUNT + ' . $deltaStoreDisc),
                        'DISCOUNT_SAVER'  => DB::raw('DISCOUNT_SAVER + ' . $deltaDiscountSvr),
                        'ROUND_OFF_AMOUNT' => DB::raw('ROUND_OFF_AMOUNT + ' . $deltaRoundOff),
                        'NET_AMOUNT'        => DB::raw('NET_AMOUNT + ' . $deltaNetAmount),
                        'SR_AMOUNT'         => DB::raw('SR_AMOUNT + ' . $deltaSrAmount),
                        'ROUND_2_AMOUNT'      => DB::raw('ROUND_2_AMOUNT + ' . $deltaTax3Amount),
                    ]);

                // Re-fetch the now-updated totals and recompute
                // UNIT_SELLING_PRICE fresh, since it's a derived
                // value (not a simple running total) and must
                // reflect the row's FULL accumulated state.
                $freshTotals = DB::connection(self::CONNECTION)
                    ->table(self::LINE_TABLE)
                    ->where('Id', $existingLine->Id)
                    ->first([
                        'QUANTITY', 'ORIGINAL_RATE', 'GLOBAL_DISCOUNT', 'STORE_DISCOUNT',
                        'SUPER_SAVER', 'DISCOUNT_SAVER', 'FUTURE_DISCOUNT',
                        'CGST_AMOUNT', 'SGST_AMOUNT',
                    ]);

                $freshQty = abs((float) $freshTotals->QUANTITY);

                if ($freshQty > 0) {
                    $newUnitSellingPrice =
                        (($freshQty * (float) $freshTotals->ORIGINAL_RATE)
                            - ((float) $freshTotals->GLOBAL_DISCOUNT + (float) $freshTotals->STORE_DISCOUNT + (float) $freshTotals->SUPER_SAVER + (float) $freshTotals->DISCOUNT_SAVER + (float) $freshTotals->FUTURE_DISCOUNT)
                            - (abs((float) $freshTotals->CGST_AMOUNT) + abs((float) $freshTotals->SGST_AMOUNT)))
                        / $freshQty;

                    DB::connection(self::CONNECTION)
                        ->table(self::LINE_TABLE)
                        ->where('Id', $existingLine->Id)
                        ->update(['UNIT_SELLING_PRICE' => $newUnitSellingPrice]);
                }
            } else {
                $nextLineNumber = (int) DB::connection(self::CONNECTION)
                    ->table(self::LINE_TABLE)
                    ->where('TRANSACTION_NUMBER', $transactionNumber)
                    ->max('LINE_NUMBER');
                $nextLineNumber++;

                $newUnitSellingPrice =
                    (($qtyAbs * $rate)
                        - ($deltaGlobalDisc + $deltaStoreDisc + 0 + $deltaDiscountSvr + 0)
                        - ($deltaCgstAmount + $deltaSgstAmount))
                    / $qtyAbs;

                DB::connection(self::CONNECTION)->table(self::LINE_TABLE)->insert([
                    'TRANSACTION_TYPE'    => $type,
                    'ACCOUNTING_DATE'     => $first->Vouch_Date,
                    'TRANSACTION_NUMBER'  => $transactionNumber,
                    'ITEM_NUMBER'         => $first->User_Code,
                    'DESCRIPTION'         => null,
                    'LINE_NUMBER'         => $nextLineNumber,
                    'QUANTITY'            => $deltaQty,
                    'UNIT_SELLING_PRICE'  => $newUnitSellingPrice,
                    'ORIGINAL_RATE'       => $rate,
                    'UNIT_OF_MEASURE'     => 'Each',
                    'ACCOUNT_CLASS'       => 'Revenue',
                    'ACCOUNT_COMBINATION' => null,
                    'POS_LOG_ID'          => $posLogId,
                    'SUBINVENTORY_STORE'  => 'Main-Salea',
                    'LOCATOR'             => 'MAIN',
                    'LINE_DEPLETED'       => null,
                    'ERROR_MESSAGE'       => null,
                    'LOT_NUMBER'          => $lotNumberValue,
                    'IGST_RATE_CODE'      => $deltaIgstAmount > 0 ? $this->getTaxRateCode('IGST', (float) $first->IGST_Per) : null,
                    'SGST_RATE_CODE'      => $deltaIgstAmount > 0 ? null : $this->getTaxRateCode('SGST', (float) $first->SGST_Per),
                    'CGST_RATE_CODE'      => $deltaIgstAmount > 0 ? null : $this->getTaxRateCode('CGST', (float) $first->CGST_Per),
                    'IGST_AMOUNT' => $deltaIgstAmount > 0 ? $signedIgst : null,
                    'CGST_AMOUNT' => $deltaIgstAmount > 0 ? null : $signedCgst,
                    'SGST_AMOUNT' => $deltaIgstAmount > 0 ? null : $signedSgst,
                    'BASE_SALE_PRICE'     => $bspPerUnit,
                    'MEMO_LINE_NAME'               => null,
                    'MEMO_LINE_ITEM_NUMBER'        => null,
                    'MEMO_LINE_ITEM_CATEGORY_CODE' => $categoryMap[$first->User_Code] ?? null,
                    'CREATED_AT'                   => now(),
                    'GLOBAL_DISCOUNT'              => $deltaGlobalDisc,
                    'STORE_DISCOUNT'               => $deltaStoreDisc,
                    'SUPER_SAVER'                  => 0,
                    'DISCOUNT_SAVER'               => $deltaDiscountSvr,
                    'FUTURE_DISCOUNT'              => 0,
                    'ROUND_OFF_AMOUNT'             => $deltaRoundOff,
                    'NET_AMOUNT'                   => $deltaNetAmount,
                    'SR_AMOUNT'                    => $deltaSrAmount,
                    'ROUND_2_AMOUNT'                 => $deltaTax3Amount,
                    'Vouch_Code'          => $first->Vouch_Code,
                    'Branch_Code'         => $branchCode,
                    'Item_Det_Code'       => $first->Item_Det_Code,
                    'New_Vouch_Num'       => $first->New_Vouch_Num,
                ]);
            }

            $linesAffected++;

            foreach ($group as $row) {
                DB::connection(self::CONNECTION)->table(self::LINE_TABLE . '_Processed')->insert([
                    'Vouch_Code'    => $row->Vouch_Code,
                    'Item_Det_Code' => $row->Item_Det_Code,
                    'Lot_Code'      => $row->Lot_Code,
                    'Branch_Code'   => $branchCode,
                ]);
            }
        } // end inner bySaleOrSr loop
        } // end outer byItemLot loop

        // ── Round-Off line — har type (SL / SR) ke liye apne hi
        //    header ke andar ek ROUND OFF line (Qty=1,
        //    UNIT_SELLING_PRICE = us type ka signed round-off).
        //    Re-run pe accumulate hoti hai.
        $roundOffTouched = []; // transaction numbers jinki ROUND OFF line is run me badli
        foreach ([self::TYPE_SALE, self::TYPE_RETURN] as $type) {
            $roundOffDelta = round($delta[$type]['roundOff'], 2);

            if ($roundOffDelta == 0) {
                continue;
            }
            $roundOffPrice = $roundOffDelta; // SR me qty already -1 hai
            // Is run me header touch hua ho to $headerRefs se, warna DB se.
            $ref = $headerRefs[$type] ?? null;

            if (!$ref) {
                $existingHeader = DB::connection(self::CONNECTION)
                    ->table(self::HEADER_TABLE)
                    ->where('Branch_Code', $branchCode)
                    ->whereDate('TRANSACTION_DATE', $date)
                    ->where('TRANSACTION_TYPE', $type)
                    ->first();

                if (!$existingHeader) {
                    continue;
                }

                $ref = [
                    'transactionNumber' => $existingHeader->TRANSACTION_NUMBER,
                    'posLogId'          => $existingHeader->POS_LOG_ID,
                ];
            }

            $roundOffTransactionNumber = $ref['transactionNumber'];
            $roundOffPosLogId          = $ref['posLogId'];
            $roundOffTouched[]         = $roundOffTransactionNumber;

            $existingRoundOffLine = DB::connection(self::CONNECTION)
                ->table(self::LINE_TABLE)
                ->where('Branch_Code', $branchCode)
                ->where('TRANSACTION_NUMBER', $roundOffTransactionNumber)
                ->where('DESCRIPTION', 'ROUND OFF')
                ->first();

            if ($existingRoundOffLine) {
                DB::connection(self::CONNECTION)
                    ->table(self::LINE_TABLE)
                    ->where('Id', $existingRoundOffLine->Id)
                    ->update([
                        'UNIT_SELLING_PRICE' => DB::raw('UNIT_SELLING_PRICE + (' . $roundOffPrice . ')'),
                    ]);
            } else {
                $nextLineNumber = (int) DB::connection(self::CONNECTION)
                    ->table(self::LINE_TABLE)
                    ->where('TRANSACTION_NUMBER', $roundOffTransactionNumber)
                    ->max('LINE_NUMBER');
                $nextLineNumber++;

                DB::connection(self::CONNECTION)->table(self::LINE_TABLE)->insert([
                    'TRANSACTION_TYPE'    => $type,
                    'ACCOUNTING_DATE'     => $date,
                    'TRANSACTION_NUMBER'  => $roundOffTransactionNumber,
                    'ITEM_NUMBER'         => null,
                    'DESCRIPTION'         => 'ROUND OFF',
                    'LINE_NUMBER'         => $nextLineNumber,
                    'QUANTITY' => $type === self::TYPE_RETURN ? -1 : 1,
                    'UNIT_SELLING_PRICE'  => $roundOffPrice,
                    'ORIGINAL_RATE'       => null,
                    'UNIT_OF_MEASURE'     => 'Each',
                    'ACCOUNT_CLASS'       => 'Revenue',
                    'ACCOUNT_COMBINATION' => null,
                    'POS_LOG_ID'          => $roundOffPosLogId,
                    'SUBINVENTORY_STORE'  => null,
                    'LOCATOR'             => null,
                    'LINE_DEPLETED'       => null,
                    'ERROR_MESSAGE'       => null,
                    'LOT_NUMBER'          => null,
                    'IGST_RATE_CODE'      => null,
                    'SGST_RATE_CODE'      => null,
                    'CGST_RATE_CODE'      => null,
                    'IGST_AMOUNT'         => null,
                    'CGST_AMOUNT'         => null,
                    'SGST_AMOUNT'         => null,
                    'BASE_SALE_PRICE'     => null,
                    'MEMO_LINE_NAME'               => null,
                    'MEMO_LINE_ITEM_NUMBER'        => null,
                    'MEMO_LINE_ITEM_CATEGORY_CODE' => null,
                    'CREATED_AT'                   => now(),
                    'GLOBAL_DISCOUNT'              => null,
                    'STORE_DISCOUNT'               => null,
                    'SUPER_SAVER'                  => null,
                    'DISCOUNT_SAVER'               => null,
                    'FUTURE_DISCOUNT'              => null,
                    'ROUND_OFF_AMOUNT'             => null,
                    'NET_AMOUNT'                   => null,
                    'SR_AMOUNT'                    => null,
                    'ROUND_2_AMOUNT'               => null,
                    'Vouch_Code'          => 0,
                    'Branch_Code'         => $branchCode,
                    'Item_Det_Code'       => 0,
                    'New_Vouch_Num'       => 0,
                ]);
            }
        }

        // ── Header AMOUNT = Line table ka total (SL aur SR dono),
        //    ROUND OFF line included: SUM(Qty * USP + SGST + CGST).
        //    Delta add nahi hota, har run me Line se dobara nikalta hai,
        //    isliye Header aur Line hamesha match karenge (re-run pe bhi).
        $amountTxns = array_unique(array_merge(
            array_column($headerRefs, 'transactionNumber'),
            $roundOffTouched
        ));

        foreach ($amountTxns as $amountTxn) {
            $lineTotal = DB::connection(self::CONNECTION)
                ->table(self::LINE_TABLE)
                ->where('TRANSACTION_NUMBER', $amountTxn)
                ->selectRaw('SUM(QUANTITY * UNIT_SELLING_PRICE + ISNULL(SGST_AMOUNT, 0) + ISNULL(CGST_AMOUNT, 0)) AS total')
                ->first();

            DB::connection(self::CONNECTION)
                ->table(self::HEADER_TABLE)
                ->where('TRANSACTION_NUMBER', $amountTxn)
                ->update(['AMOUNT' => round((float) ($lineTotal->total ?? 0), 6)]);
        }

        $result = [
            'headers' => count($headerRefs) . ' type(s) touched',
            'lines'   => $linesAffected,
        ];

        DB::connection(self::CONNECTION)->table('Central_Sale_Sync_AuditLog')->insert([
            'Action'       => 'SYNC',
            'Branch_Code'  => $branchCode,
            'Sync_Date'    => $date,
            'Headers_Info' => $result['headers'],
            'Lines_Count'  => $linesAffected,
            'Created_At'   => now(),
        ]);

        return $result;
    }
}