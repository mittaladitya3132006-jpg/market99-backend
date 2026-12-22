<?php

namespace App\Console\Commands;

use App\Services\ApiConfigService;
use Illuminate\Console\Command;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class GstVerifyBatchCommand extends Command
{
    protected $signature = 'gst:verify-batch
                            {--file=* : Input file(s) in storage/app/, one GSTIN per line. Repeat --file for each file}
                            {--delay=3 : Delay in seconds between API calls}';

    protected $description = 'Hit GSTZen API for each GSTIN in the input file(s) and export results to Excel + JSON, one output set per input file';

    public function __construct(private ApiConfigService $apiConfigService)
    {
        parent::__construct();
    }

    public function handle()
    {
        $files = $this->option('file');
        $delay = (int) $this->option('delay');

        if (empty($files)) {
            $this->error('Provide at least one --file=filename.txt');
            return 1;
        }

        foreach ($files as $fileName) {
            $this->info("=== Processing {$fileName} ===");
            $this->processFile($fileName, $delay);
            $this->newLine();
        }

        $this->info('All files processed.');
        return 0;
    }

    protected function processFile(string $fileName, int $delay): void
    {
        $filePath = storage_path("app/{$fileName}");

        if (! file_exists($filePath)) {
            $this->error("File not found: storage/app/{$fileName}");
            return;
        }

        $gstNumbers = collect(explode("\n", file_get_contents($filePath)))
            ->map(fn ($line) => trim($line))
            ->filter() // remove empty lines
            ->values();

        if ($gstNumbers->isEmpty()) {
            $this->error("No GST numbers found in {$fileName}.");
            return;
        }

        $this->info("Found {$gstNumbers->count()} GST numbers.");

        $results = [];
        $bar = $this->output->createProgressBar($gstNumbers->count());
        $bar->start();

        foreach ($gstNumbers as $gstin) {
            $results[] = $this->verifyGstin($gstin);
            $bar->advance();

            if ($gstin !== $gstNumbers->last()) {
                sleep($delay);
            }
        }

        $bar->finish();
        $this->newLine();

        // use the input filename (without extension) as the output name,
        // so each input file gets its own clearly-named output pair
        $baseName = pathinfo($fileName, PATHINFO_FILENAME);

        $this->exportJson($results, $baseName);
        $this->exportExcel($results, $baseName);

        $this->info("Saved: storage/app/gst-verification/{$baseName}.json and .xlsx");
    }

    protected function verifyGstin(string $gstin): array
    {
        try {
            $result = $this->apiConfigService->call(
                'GSTZEN_VALIDATOR',
                ['gstin' => $gstin]
            );

            $apiResponse = $result['response'];

            $apiFailed = ! $result['success']
                || (isset($apiResponse['status']) && $apiResponse['status'] === 0)
                || ! isset($apiResponse['valid']);

            if ($apiFailed) {
                return [
                    'gstin' => $gstin,
                    'valid' => false,
                    'error' => $apiResponse['message'] ?? 'GST API call failed',
                ];
            }

            $data = $apiResponse;
            $details = $data['company_details'] ?? [];
            $stateInfo = $details['state_info'] ?? [];
            $pradr = $details['pradr'] ?? [];
            $adadr = $details['adadr'] ?? [];

            $addressFields = fn ($a) => [
                'addr'            => $a['addr'] ?? '',
                'loc'             => $a['loc'] ?? '',
                'pincode'         => $a['pincode'] ?? '',
                'street'          => $a['street'] ?? '',
                'addr1'           => $a['addr1'] ?? '',
                'addr2'           => $a['addr2'] ?? '',
                'city'            => $a['city'] ?? '',
                'district'        => $a['district'] ?? '',
                'pinc'            => $a['pinc'] ?? '',
                'building_number' => $a['building_number'] ?? '',
                'building_name'   => $a['building_name'] ?? '',
                'floor_number'    => $a['floor_number'] ?? '',
                'locality'        => $a['locality'] ?? '',
                'landmark'        => $a['landmark'] ?? '',
                'state_in_address'=> $a['state_in_address'] ?? '',
                'latitude'        => $a['latitude'] ?? '',
                'longitude'       => $a['longitude'] ?? '',
                'geocode_level'   => $a['geocode_level'] ?? '',
            ];

            $addresses = [];

            if (! empty($pradr)) {
                $addresses[] = array_merge(['type' => 'Principal'], $addressFields($pradr));
            }

            foreach ($adadr as $addr) {
                $addresses[] = array_merge(['type' => 'Additional'], $addressFields($addr));
            }

            return [
                'status'            => $data['status'] ?? null,
                'gstin'             => $data['gstin'] ?? $gstin,
                'valid'             => $data['valid'] ?? false,
                'legal_name'        => $details['legal_name'] ?? null,
                'trade_name'        => $details['trade_name'] ?? null,
                'company_status'   => $details['company_status'] ?? null,
                'pan'               => $details['pan'] ?? null,
                'state'             => $details['state'] ?? null,
                'state_code'        => $stateInfo['code'] ?? null,
                'state_name'        => $stateInfo['name'] ?? null,
                'state_alpha_code'  => $stateInfo['alpha_code'] ?? null,
                'registration_date' => $details['registration_date'] ?? null,
                'gst_type'          => $details['gst_type'] ?? null,
                'addresses'         => $addresses,
                'error'             => null,
                'raw_response'      => $data,
            ];
        } catch (\Throwable $e) {
            return [
                'gstin' => $gstin,
                'valid' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    protected function exportJson(array $results, string $baseName): void
    {
        $dir = storage_path('app/gst-verification');

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        file_put_contents(
            "{$dir}/{$baseName}.json",
            json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
        );
    }

    protected function exportExcel(array $results, string $baseName): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $headers = [
            'Status', 'GSTIN', 'Valid', 'Legal Name', 'Trade Name', 'Company Status', 'PAN',
            'State', 'State Code', 'State Name', 'State Alpha Code', 'Registration Date', 'GST Type',
            'Address Type', 'Full Address', 'Locality (loc)', 'Pincode', 'Street', 'Address Line 1', 'Address Line 2',
            'City', 'District', 'Pin (pinc)', 'Building Number', 'Building Name', 'Floor Number',
            'Locality', 'Landmark', 'State In Address', 'Latitude', 'Longitude', 'Geocode Level', 'Error',
        ];
        $sheet->fromArray($headers, null, 'A1');

        $row = 2;
        foreach ($results as $r) {
            $baseRow = [
                $r['status'] ?? '',
                $r['gstin'] ?? '',
                ($r['valid'] ?? false) ? 'Yes' : 'No',
                $r['legal_name'] ?? '',
                $r['trade_name'] ?? '',
                $r['company_status'] ?? '',
                $r['pan'] ?? '',
                $r['state'] ?? '',
                $r['state_code'] ?? '',
                $r['state_name'] ?? '',
                $r['state_alpha_code'] ?? '',
                $r['registration_date'] ?? '',
                $r['gst_type'] ?? '',
            ];

            $addresses = $r['addresses'] ?? [];

            if (empty($addresses)) {
                $sheet->fromArray([...$baseRow, '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', $r['error'] ?? ''], null, "A{$row}");
                $row++;
                continue;
            }

            foreach ($addresses as $addr) {
                $sheet->fromArray([
                    ...$baseRow,
                    $addr['type'] ?? '',
                    $addr['addr'] ?? '',
                    $addr['loc'] ?? '',
                    $addr['pincode'] ?? '',
                    $addr['street'] ?? '',
                    $addr['addr1'] ?? '',
                    $addr['addr2'] ?? '',
                    $addr['city'] ?? '',
                    $addr['district'] ?? '',
                    $addr['pinc'] ?? '',
                    $addr['building_number'] ?? '',
                    $addr['building_name'] ?? '',
                    $addr['floor_number'] ?? '',
                    $addr['locality'] ?? '',
                    $addr['landmark'] ?? '',
                    $addr['state_in_address'] ?? '',
                    $addr['latitude'] ?? '',
                    $addr['longitude'] ?? '',
                    $addr['geocode_level'] ?? '',
                    $r['error'] ?? '',
                ], null, "A{$row}");
                $row++;
            }
        }

        // auto width for readability (33 columns, goes past Z, so use column index not range())
        for ($i = 1; $i <= count($headers); $i++) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);
        $path = storage_path("app/gst-verification/{$baseName}.xlsx");

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        $writer->save($path);
    }
}