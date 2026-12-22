<?php
// app/Http/Controllers/Api/SaleReportXmlController.php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use App\Mail\BranchSaleReportUrlMail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
class SaleReportXmlController extends Controller
{
    private const DB_CONN = 'sqlsrv2';
    private const STATUSES = ['PENDING', 'ACTIVE', 'INACTIVE'];

    // Sirf is code se upar ke branches store maane jaate hain (ECOMMERCE, H.O, warehouse waghera nahi)
    private const MIN_STORE_BRANCH_CODE = 5002;
    /**
     * GET /api/sale-report/xml
     * Params: from_date (required), to_date (required),
     *         branch_code (required), unique_no (required — validated against branch_code_map.json)
     *         format (optional: xml [default] | xlsx)
     */
    public function export(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'from_date'   => 'required|date',
            'to_date'     => 'required|date',
            'branch_code' => 'required|string',
            'unique_no'   => 'required|string',
            'format'      => 'nullable|in:xml,xlsx',
        ]);

        if ($validator->fails()) {
            return $this->linkErrorPage(
                'This link is incomplete',
                'Some parts of this link are missing or incorrect. Please use the complete link exactly as shared by Market99.',
                422
            );
        }

        // ── Validate branch_code + unique_no against the map ────────────
        $tokenState = $this->branchTokenState($request->branch_code, $request->unique_no);

        if ($tokenState === 'invalid') {
            return $this->linkErrorPage(
                'This link is not valid',
                'The link is incorrect, or it has been replaced by a newer one. Please contact to the Market99 support team at adsr@market99.com',
                401
            );
        }

        if ($tokenState === 'inactive') {
            return $this->linkErrorPage(
                'This report link is not active',
                'This link has been deactivated or is still waiting to be activated. Please contact to the Market99 support team at adsr@market99.com',
                403
            );
        }

        $fromDate = $request->from_date;
        $toDate   = $request->to_date;
        $nextDay  = date('Y-m-d', strtotime($toDate . ' +1 day'));

        $finYear = $this->currentFy(); // e.g. "20262027"

        // ── Branch filter (always applied, since branch_code is required) ──
        $branchFilter = ' AND HD.Branch_Code IN (' . $this->intList($request->branch_code) . ') ';

        $bindings = [
            $fromDate, $nextDay,          // SL_Head_All CTE date filter
            $fromDate, $nextDay,          // main join date filter
        ];

        $sql = "
;WITH
SL_Head_All As (
    Select HD.Vouch_Num, HD.Vouch_Date, HD.Vouch_Code, HD.Branch_Code, HD.Series_Code, HD.Number_,
           HD.Vouch_time, HD.Comm_Calc_Code, HD.Deleted, HD.Stock_Trans, HD.New_Vouch_Num,
           '{$finYear}' as FY, 1 as Post_In_Accounts
    FROM SL_Head{$finYear} as HD
    WHERE HD.Vouch_Date>=? AND HD.Vouch_Date<?
)
,SL_Txn_All As (
    Select TXN.Vouch_Code, TXN.Lot_Code, TXN.Comm_Calc_Code, TXN.Sale_or_SR, TXN.Sa_Subs_Lot,
           '{$finYear}' as FY, TXN.Tot_Qty, TXN.Rate,
           TXN.calc_commission, TXN.calc_sp_commission, TXN.calc_rdf, TXN.Calc_Scheme_U, TXN.Calc_Scheme_Rs,
           TXN.calc_spdisc, TXN.calc_tax_1, TXN.calc_tax_3, TXN.calc_sur_on_tax3,
           TXN.Calc_Gross_Amt, TXN.Calc_Round,TXN.Calc_Net_Amt
    FROM SL_Txn{$finYear} as TXN
)
,SL_Head_1_All As (
    Select HD.Vouch_Code, HD.Remarks1, HD.Remarks2, HD.Remarks3, '{$finYear}' as FY
    FROM SL_Head1{$finYear} as HD
)
SELECT
    BM.Branch_Code
   ,HD.Vouch_Code
   ,MAX(BS.Series) AS Bill_Series
   ,HD.number_
   ,HD.Vouch_Date
   ,HD.Vouch_Time
   ,SUM(Txn.Calc_Gross_Amt) As Gross_Amt
   ,SUM(TXN.Calc_Net_Amt) AS Net_Amt
   ,SUM(TXN.Tot_Qty * TXN.Rate) As UDAmt
   ,sum(0 + TXN.calc_commission + TXN.calc_sp_commission + TXN.calc_rdf + TXN.Calc_Scheme_U + TXN.Calc_Scheme_Rs + TXN.calc_spdisc) As Calc_Net_Amt
   ,TXN.Sale_Or_Sr
   ,BM.Branch_Name
   ,{$finYear} As Fin_Year
   ,HD.New_Vouch_num
   ,'' as Membership_No
   ,'' as First_Name
   ,'' as Last_Name
   ,'' as Mobile_No
   ,'' as EMail
   ,MAX(SLHead1.Remarks1) as Remarks1
   ,MAX(SLHead1.Remarks2) as Remarks2
   ,MAX(SLHead1.Remarks3) as Remarks3
   ,SUM(Txn.calc_tax_3 + Txn.calc_sur_on_tax3) As Tot_Tax3_Amt
   ,0 as sur_on_tax3
   ,SUM(Txn.calc_tax_1) As Tot_Tax1_Amt
   ,sum(case when (CCI.Tax_1_ACT_GST_Type=1 or CCI.Tax_2_ACT_GST_Type=1 or CCI.Tax_3_ACT_GST_Type=1)
        then (case when TXN.sale_or_sr='SL' then TXN.calc_tax_1 else TXN.calc_tax_1*-1 end ) else 0 End) as Tot_CGSTAmt
   ,sum(case when (CCI.Tax_1_ACT_GST_Type=2 or CCI.Tax_2_ACT_GST_Type=2 or CCI.Tax_3_ACT_GST_Type=2)
        then (case when TXN.sale_or_sr='SL' then TXN.calc_tax_1 else TXN.calc_tax_1*-1 end ) else 0 End) as Tot_SGSTAmt
   ,sum(case when (CCI.Tax_1_ACT_GST_Type=3 or CCI.Tax_2_ACT_GST_Type=3 or CCI.Tax_3_ACT_GST_Type=3)
        then (case when TXN.sale_or_sr='SL' then TXN.calc_tax_1 else TXN.calc_tax_1*-1 end ) else 0 End) as Tot_IGSTAmt
   ,SUM(TXN.Tot_Qty) As Tot_Qty
   ,sum(0 + TXN.Calc_Round) As UdNet_Amt_2
   ,HD.Vouch_Num
FROM SL_Txn_All as TXN
   JOIN SL_Head_All as HD
        on TXN.Vouch_Code=HD.Vouch_Code and HD.FY=TXN.FY
        AND HD.Vouch_Date>=? AND HD.Vouch_Date<?
        AND HD.Deleted = 0
        {$branchFilter}
   JOIN Comm_Calc_Info as CCI on TXN.Comm_Calc_Code=CCI.Code
   JOIN Branch_Mst as BM on HD.Branch_Code=BM.Branch_Code
   JOIN Comm_Calc_Info As CciBm on HD.Comm_Calc_Code = CciBm.Code
   JOIN Branch_Mst As BM1 on CciBm.ST_Branch_Code=BM1.Branch_Code
        AND (HD.Stock_Trans = 0 OR (HD.Stock_Trans = 1 AND BM1.Show_ST_As_Sale = 1))
   JOIN Bill_ser AS BS on HD.Series_code=BS.Series_Code
   LEFT JOIN SL_Head_1_All as SLHead1 on HD.Vouch_Code=SLHead1.Vouch_Code and HD.FY=SLHead1.FY
GROUP BY
    BM.Branch_Code
   ,HD.Vouch_Code
   ,HD.number_
   ,HD.Vouch_Date
   ,HD.Vouch_Time
   ,TXN.Sale_Or_Sr
   ,BM.Branch_Name
   ,HD.New_Vouch_num
   ,HD.Vouch_Num
Option(RECOMPILE)
";

        $rows = DB::connection(self::DB_CONN)->select($sql, $bindings);

        // ── Build the flat transaction records once — used by both XML & XLSX ──
        $records = $this->buildRecords($rows);

        $format = $request->query('format', 'xml');

        if ($format === 'xlsx') {
            return $this->toXlsxResponse($records);
        }

        $xml = $this->toXml($records);

        return response($xml, 200)
            ->header('Content-Type', 'application/xml');
    }

    // =========================================================================
    //  BUILD FLAT TRANSACTION RECORDS (same field mapping used by XML output)
    // =========================================================================

    private function buildRecords(array $rows): array
    {
        $records = [];

        foreach ($rows as $row) {
            $r = (array) $row;

            $branchCode = $r['Branch_Code'] ?? '';
            $vouchCode  = $r['Vouch_Code'] ?? '';
            $billSeries = $r['Bill_Series'] ?? '';
            $number     = $r['number_'] ?? '';
            $vouchDate  = $r['Vouch_Date'] ?? null;
            $vouchTime  = $r['Vouch_Time'] ?? '';
            $grossAmt   = (float) ($r['Gross_Amt'] ?? 0);
            $netAmt   = (float) ($r['Net_Amt'] ?? 0);
            $calcNetAmt = (float) ($r['Calc_Net_Amt'] ?? 0);
            $tax1       = (float) ($r['Tot_Tax1_Amt'] ?? 0);
            $tax3       = (float) ($r['Tot_Tax3_Amt'] ?? 0);
            $saleOrSr   = $r['Sale_Or_Sr'] ?? '';

            $taxAmt   = $tax1 + $tax3;
            $net_Amount   = round($netAmt, 0);
            $isReturn = strtoupper((string) $saleOrSr) === 'SR';

            // ── cdate: date part only, ISO format with zero time + offset ──
            $dateOnly = $vouchDate ? date('Y-m-d', strtotime((string) $vouchDate)) : '';
            $cdate = $dateOnly ? "{$dateOnly}T00:00:00+05:30" : '';

            // ── CreateDate: same as cdate in the sample ─────────────────
            $createDate = $cdate;

            // ── TimeStamp: date + actual bill time ──────────────────────
            $timeStamp = ($dateOnly && $vouchTime) ? "{$dateOnly}T{$vouchTime}" : '';

            $receiptNo = "{$billSeries}/S{$branchCode}-{$number}";

            $records[] = [
                'POSTill'             => (string) $branchCode,
                'Shiftno'             => '1',
                'Vouch_Code'          => (string) $vouchCode,
                'ReceiptNo'           => $r['New_Vouch_num'],
                'cdate'               => $cdate,
                'BillTIme'            => (string) $vouchTime,
                'CreateDate'          => $createDate,
                'InvAmt'              => number_format($grossAmt, 2, '.', ''),
                'DiscAmt'             => $calcNetAmt,
                'TaxAmt'              => number_format($taxAmt, 2, '.', ''),
                'NetAmt'              => $isReturn ? '0.00' : number_format($net_Amount, 2, '.', ''),
                'RetAmt'              => $isReturn ? number_format($net_Amount, 2, '.', '') : '0',
                'CustomerName'        => '',
                'TRANSACTION_STATUS'  => $isReturn ? 'RETURN' : 'SALES',
                'TimeStamp'           => $timeStamp,
            ];
        }

        return $records;
    }

    // =========================================================================
    //  CONVERT RECORDS TO XML (TransactionSegment / Transaction-Object format)
    // =========================================================================

    private function toXml(array $records): string
    {
        $root = new \SimpleXMLElement('<TransactionSegment/>');

        foreach ($records as $rec) {
            $txn = $root->addChild('Transaction-Object');

            foreach ($rec as $tag => $value) {
                $txn->addChild($tag, htmlspecialchars((string) $value, ENT_XML1));
            }
        }

        return $root->asXML();
    }

    // =========================================================================
    //  CONVERT RECORDS TO XLSX (download)
    // =========================================================================

    private function toXlsxResponse(array $records)
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('SaleReport');

        if (empty($records)) {
            $sheet->setCellValue('A1', 'No data found');
        } else {
            $headers = array_keys($records[0]);
            foreach ($headers as $colIndex => $header) {
                $sheet->setCellValueByColumnAndRow($colIndex + 1, 1, $header);
            }

            foreach ($records as $rowIndex => $rec) {
                $colIndex = 1;
                foreach ($rec as $value) {
                    $sheet->setCellValueByColumnAndRow($colIndex, $rowIndex + 2, $value);
                    $colIndex++;
                }
            }

            // Auto-size columns for readability
            foreach (range(1, count($headers)) as $colIndex) {
                $sheet->getColumnDimensionByColumn($colIndex)->setAutoSize(true);
            }
        }

        $fileName = 'sale_report_' . now()->format('Ymd_His') . '.xlsx';
        $tempPath = storage_path('app/' . $fileName);

        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);

        return response()->download($tempPath, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    public function branchCodeMapList()
    {
        try {
            $branches = DB::table('branches')
                ->select('branch_code', 'branch_name')
                ->where('branch_code', '>', self::MIN_STORE_BRANCH_CODE)
                ->orderBy('branch_code')
                ->get();

            $mapByCode = collect($this->readBranchCodeMap())->keyBy('branch_code');

            $baseUrl = 'https://api.market99pos.com/api/sale-report/xml';

            $result = $branches->map(function ($b) use ($mapByCode, $baseUrl) {
                $entry    = $mapByCode->get((string) $b->branch_code);
                $uniqueNo = $entry['unique_no'] ?? null;
                $status   = $uniqueNo ? ($entry['status'] ?? 'PENDING') : 'PENDING';

                $xmlUrl  = null;
                $xlsxUrl = null;

                if ($uniqueNo) {
                    $today   = now()->format('Y-m-d');
                    $xmlUrl  = "{$baseUrl}?from_date={$today}&to_date={$today}&branch_code={$b->branch_code}&unique_no={$uniqueNo}";
                    $xlsxUrl = "{$xmlUrl}&format=xlsx";
                }

                return [
                    'branch_code'       => (string) $b->branch_code,
                    'branch_name'       => $b->branch_name,
                    'unique_no'         => $uniqueNo,
                    'created_at'        => $entry['created_at'] ?? null,
                    'has_secret'        => !empty($uniqueNo),
                    'status'            => $status,                                  // ACTIVE | PENDING | INACTIVE
                    'status_changed_at' => $entry['status_changed_at'] ?? null,
                    'status_changed_by' => $entry['status_changed_by'] ?? null,
                    'xml_url'           => $xmlUrl,
                    'xlsx_url'          => $xlsxUrl,
                ];
            })->values();

            return response()->json([
                'success' => true,
                'summary' => [
                    'total'          => $result->count(),
                    'with_secret'    => $result->where('has_secret', true)->count(),
                    'missing_secret' => $result->where('has_secret', false)->count(),
                    'active'         => $result->where('status', 'ACTIVE')->count(),
                    'pending'        => $result->where('status', 'PENDING')->count(),
                    'inactive'       => $result->where('status', 'INACTIVE')->count(),
                ],
                'data' => $result,
            ]);

        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }
    public function branchCodeMapUpsert(Request $request)
    {
        $request->validate([
            'branch_codes'   => 'nullable|array',
            'branch_codes.*' => 'string',
            'only_missing'   => 'nullable|boolean',
            'force'          => 'nullable|boolean',
        ]);

        try {
            $onlyMissing    = (bool) $request->input('only_missing', false);
            $force          = (bool) $request->input('force', false);
            $requestedCodes = $request->input('branch_codes', []);

            $allBranches = DB::table('branches')
                ->select('branch_code', 'branch_name')
                ->where('branch_code', '>', self::MIN_STORE_BRANCH_CODE)
                ->get()
                ->keyBy(fn($b) => (string) $b->branch_code);

            $map       = $this->readBranchCodeMap();
            $mapByCode = collect($map)->keyBy('branch_code');

            $targetCodes = $onlyMissing ? $allBranches->keys()->all() : $requestedCodes;

            if (empty($targetCodes)) {
                return response()->json(['success' => false, 'message' => 'No branch_codes provided'], 422);
            }

            $generated = [];
            $skipped   = [];

            foreach ($targetCodes as $code) {
                $code = (string) $code;

                if (!$allBranches->has($code)) {
                    $skipped[] = ['branch_code' => $code, 'reason' => 'Branch not found, or not a store (code must be above ' . self::MIN_STORE_BRANCH_CODE . ')'];
                    continue;
                }

                $existing         = $mapByCode->get($code);
                $alreadyHasSecret = $existing && !empty($existing['unique_no']);

                if ($alreadyHasSecret && !$force) {
                    $skipped[] = ['branch_code' => $code, 'reason' => 'Secret already exists'];
                    continue;
                }

               
                $newSecret = bin2hex(random_bytes(32));

                $mapByCode->put($code, [
                    'branch_code'       => $code,
                    'unique_no'         => $newSecret,
                    'created_at'        => now()->format('Y-m-d H:i:s'),
                    'status'            => 'PENDING',     
                    'status_changed_at' => now()->format('Y-m-d H:i:s'),
                    'status_changed_by' => $this->actor($request),
                ]);

                $generated[] = [
                    'branch_code' => $code,
                    'branch_name' => $allBranches->get($code)->branch_name ?? null,
                    'unique_no'   => $newSecret,
                ];
            }

            $this->writeBranchCodeMap($mapByCode->values()->all());

            return response()->json([
                'success'   => true,
                'message'   => count($generated) . ' secret(s) generated/updated, ' . count($skipped) . ' skipped',
                'generated' => $generated,
                'skipped'   => $skipped,
            ]);

        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }
        /**
     * POST /api/sale-report/branch-code-map/status
     * Body: { "branch_codes": ["5080", "5081"], "status": "ACTIVE" | "INACTIVE" | "PENDING" }
     * Ek ya kai stores ka link ek saath activate / deactivate karta hai, aur kisne kab badla wo record karta hai.
     */
    public function branchCodeMapSetStatus(Request $request)
    {
        $request->validate([
            'branch_codes'   => 'required|array|min:1',
            'branch_codes.*' => 'string',
            'status'         => 'required|in:ACTIVE,INACTIVE,PENDING',
        ]);

        try {
            $status = $request->input('status');
            $by     = $this->actor($request);
            $now    = now()->format('Y-m-d H:i:s');

            $mapByCode = collect($this->readBranchCodeMap())->keyBy('branch_code');
            $changed   = [];
            $skipped   = [];

            foreach (array_unique($request->input('branch_codes')) as $code) {
                $code  = (string) $code;
                $entry = $mapByCode->get($code);

                if (!$entry || empty($entry['unique_no'])) {
                    $skipped[] = ['branch_code' => $code, 'reason' => 'No link generated yet, generate the secret first'];
                    continue;
                }

                if (($entry['status'] ?? 'PENDING') === $status) {
                    $skipped[] = ['branch_code' => $code, 'reason' => "Already {$status}"];
                    continue;
                }

                $entry['status']            = $status;
                $entry['status_changed_at'] = $now;
                $entry['status_changed_by'] = $by;
                $mapByCode->put($code, $entry);
                $changed[] = $code;
            }

            if ($changed) {
                $this->writeBranchCodeMap($mapByCode->values()->all());
            }

            return response()->json([
                'success' => true,
                'message' => count($changed) . " set to {$status}, " . count($skipped) . ' skipped',
                'changed' => $changed,
                'skipped' => $skipped,
            ]);

        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    // Kisne badlav kiya: login user ka user_uid (jaise sm-jpm), nahi to id
    private function actor(Request $request): ?string
    {
        $u = $request->user();

        return $u ? (string) ($u->user_uid ?? $u->id) : null;
    }
public function branchCodeMapSendMail(Request $request)
{
    $request->validate([
        'branch_code'   => 'required|string',
        'to'            => 'required|array|min:1',
        'to.*'          => 'required|email',
        'cc'            => 'nullable|array',
        'cc.*'          => 'email',
        'bcc'           => 'nullable|array',
        'bcc.*'         => 'email',
        'subject'       => 'required|string|max:255',
        'body'          => 'required|string',
    ]);

    try {
        $branch = DB::table('branches')
            ->where('branch_code', $request->branch_code)
            ->first();

        if (!$branch) {
            return response()->json(['success' => false, 'message' => 'Branch not found'], 404);
        }

        $mailable = new BranchSaleReportUrlMail(
            mailSubject: $request->subject,
            bodyText: $request->body,
        );

        $mail = Mail::to($request->to);

        if (!empty($request->cc)) {
            $mail->cc($request->cc);
        }
        if (!empty($request->bcc)) {
            $mail->bcc($request->bcc);
        }

        $mail->send($mailable);

        return response()->json([
            'success' => true,
            'message' => 'Mail sent to ' . implode(', ', $request->to),
        ]);

    } catch (\Throwable $e) {
        return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
    }
}

public function mailConfig()
{
    return response()->json([
        'success' => true,
        'from_address' => config('mail.from.address'),
        'from_name'    => config('mail.from.name'),
    ]);
}
    // =========================================================================
    //  VALIDATE branch_code + unique_no AGAINST branch_code_map.json
    // =========================================================================

    // Browser mein khulne wale link ke liye chhota HTML page (JSON nahi). Status code waisa hi rehta hai.
    private function linkErrorPage(string $title, string $message, int $status): Response
    {
        $t = e($title);
        $m = e($message);

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>{$t}</title>
<style>
  :root { color-scheme: light dark; }
  body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
         font-family: system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; background: #fff; color: #202124; }
  .box { max-width: 520px; padding: 32px 24px; }
  .icon { width: 40px; height: 40px; color: #5f6368; margin-bottom: 20px; }
  h1 { font-size: 24px; font-weight: 500; margin: 0 0 12px; }
  p { font-size: 15px; line-height: 1.55; color: #5f6368; margin: 0 0 10px; }
  .code { font-size: 12px; color: #80868b; margin-top: 18px; letter-spacing: .02em; }
  @media (prefers-color-scheme: dark) {
    body { background: #202124; color: #e8eaed; }
    p, .icon { color: #9aa0a6; }
  }
</style>
</head>
<body>
  <div class="box">
    <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
      <circle cx="12" cy="12" r="10"/>
      <line x1="12" y1="7.5" x2="12" y2="12.5"/>
      <circle cx="12" cy="16" r=".6" fill="currentColor"/>
    </svg>
    <h1>{$t}</h1>
    <p>{$m}</p>
    <div class="code">Error {$status} &middot; Market99</div>
  </div>
</body>
</html>
HTML;

        return response($html, $status)
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Cache-Control', 'no-store')
            ->header('X-Robots-Tag', 'noindex');
    }

    // invalid = branch/secret galat, inactive = secret sahi par link ACTIVE nahi, ok = chalega
    private function branchTokenState(string $branchCode, string $uniqueNo): string
    {
        foreach ($this->readBranchCodeMap() as $entry) {
            if (
                isset($entry['branch_code'], $entry['unique_no'])
                && (string) $entry['branch_code'] === $branchCode
                && hash_equals((string) $entry['unique_no'], $uniqueNo)
            ) {
                return ($entry['status'] ?? 'ACTIVE') === 'ACTIVE' ? 'ok' : 'inactive';
            }
        }

        return 'invalid';
    }

    // =========================================================================
    //  branch_code_map.json READ/WRITE HELPERS
    // =========================================================================

    private function readBranchCodeMap(): array
    {
        $path = storage_path('app/branch_code_map.json');

        if (!file_exists($path)) {
            return [];
        }

        $decoded = json_decode(file_get_contents($path), true);

        if (!is_array($decoded)) {
            return [];
        }

        // Purani entries (status ke bina) jo pehle se chal rahi thi unhe ACTIVE maante hain,
        // taaki aaj ke koi bhi link band na ho. Jo secret ke bina hain wo PENDING.
        return array_map(function ($e) {
            if (empty($e['status']) || !in_array($e['status'], self::STATUSES, true)) {
                $e['status'] = !empty($e['unique_no']) ? 'ACTIVE' : 'PENDING';
            }

            return $e;
        }, array_values(array_filter($decoded, 'is_array')));
    }

    private function writeBranchCodeMap(array $data): void
    {
        $path = storage_path('app/branch_code_map.json');

        file_put_contents(
            $path,
            json_encode(array_values($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            LOCK_EX
        );
    }

    // =========================================================================
    //  HELPERS
    // =========================================================================

    /**
     * Convert a comma-separated string of codes into a safe SQL IN() list.
     * Only allows digits/commas — prevents SQL injection via this param.
     */
    private function intList(string $value): string
    {
        $parts = array_filter(array_map('trim', explode(',', $value)), 'is_numeric');

        return $parts ? implode(',', $parts) : '0';
    }

    private function currentFy(): string
    {
        $now = now();
        $year = $now->month >= 4 ? $now->year : $now->year - 1;
        return "{$year}" . ($year + 1);
    }
}