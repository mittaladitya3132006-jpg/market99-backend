<?php

namespace App\Console\Commands;

use App\Models\Einvoice;
use App\Services\GSTZen\GSTZenEInvoiceService;
use App\Services\GSTZen\EInvoicePdfBuilder;
use Illuminate\Console\Command;

class TestGSTZenEInvoice extends Command
{
    protected $signature = 'gstzen:test-einvoice {--email= : Customer email to send the PDF to}';
    protected $description = 'Push a static sample invoice JSON to GSTZen and generate the PDF, for testing only';

    public function handle(GSTZenEInvoiceService $gstzenService, EInvoicePdfBuilder $pdfBuilder)
    {
        $invoicePayload = [
            "Version" => "1.1",
            "TranDtls" => [
                "TaxSch" => "GST",
                "SupTyp" => "B2B",
                "RegRev" => "N",
                "IgstOnIntra" => "N",
            ],
            "DocDtls" => [
                "Typ" => "INV",
                "No" => "26-27/DEM/56",
                "Dt" => "13/07/2026",
            ],
            "SellerDtls" => [
                "Gstin" => "29AADCG4992P1ZP",
                "LglNm" => "GSTZEN DEMO PRIVATE LIMITED",
                "Addr1" => "Manyata Tech Park",
                "Loc" => "BANGALORE",
                "Pin" => 560077,
                "Stcd" => "29",
            ],
            "BuyerDtls" => [
                "Gstin" => "06AAMCS8709B1ZA",
                "LglNm" => "Quality Products Private Limited",
                "Pos" => "06",
                "Addr1" => "133, Mahatma Gandhi Road",
                "Loc" => "HARYANA",
                "Pin" => 121009,
                "Stcd" => "06",
            ],
            "DispDtls" => [
                "Nm" => "Maharashtra Storage",
                "Addr1" => "133, Mahatma Gandhi Road",
                "Loc" => "Bhiwandi",
                "Pin" => 400001,
                "Stcd" => "27",
            ],
            "ShipDtls" => [
                "Gstin" => "URP",
                "LglNm" => "Quality Products Construction Site",
                "Addr1" => "Anna Salai",
                "Loc" => "Chennai",
                "Pin" => 600001,
                "Stcd" => "33",
            ],
            "ItemList" => [
                [
                    "ItemNo" => 0,
                    "SlNo" => "1",
                    "IsServc" => "N",
                    "PrdDesc" => "Computer Hardware - Keyboard and Mouse",
                    "HsnCd" => "3205",
                    "Qty" => 25,
                    "FreeQty" => 0,
                    "Unit" => "PCS",
                    "UnitPrice" => 200,
                    "TotAmt" => 5000,
                    "Discount" => 0,
                    "PreTaxVal" => 0,
                    "AssAmt" => 5000,
                    "GstRt" => 18,
                    "IgstAmt" => 900,
                    "CgstAmt" => 0,
                    "SgstAmt" => 0,
                    "CesRt" => 0,
                    "CesAmt" => 0,
                    "CesNonAdvlAmt" => 0,
                    "StateCesRt" => 0,
                    "StateCesAmt" => 0,
                    "StateCesNonAdvlAmt" => 0,
                    "OthChrg" => 0,
                    "TotItemVal" => 5900,
                ],
                [
                    "ItemNo" => 2,
                    "SlNo" => "2",
                    "IsServc" => "N",
                    "PrdDesc" => "GIFT PAPER BAG",
                    "HsnCd" => "32059976",
                    "Qty" => 1,
                    "FreeQty" => 0,
                    "Unit" => "PCS",
                    "UnitPrice" => 200,
                    "TotAmt" => 5000,
                    "Discount" => 0,
                    "PreTaxVal" => 0,
                    "AssAmt" => 5000,
                    "GstRt" => 18,
                    "IgstAmt" => 900,
                    "CgstAmt" => 0,
                    "SgstAmt" => 0,
                    "CesRt" => 0,
                    "CesAmt" => 0,
                    "CesNonAdvlAmt" => 0,
                    "StateCesRt" => 0,
                    "StateCesAmt" => 0,
                    "StateCesNonAdvlAmt" => 0,
                    "OthChrg" => 0,
                    "TotItemVal" => 5900,
                ],
            ],
            "ValDtls" => [
                "AssVal" => 5000,
                "CgstVal" => 0,
                "SgstVal" => 0,
                "IgstVal" => 900,
                "CesVal" => 0,
                "StCesVal" => 0,
                "Discount" => 0,
                "OthChrg" => 0,
                "RndOffAmt" => 0,
                "TotInvVal" => 5900,
            ],
        ];

        $this->info('Pushing static payload to GSTZen...');

        // Create the DB record first so we always have a row, even if a later step fails
        $einvoice = Einvoice::create([
            'invoice_no'      => $invoicePayload['DocDtls']['No'],
            'invoice_date'    => $invoicePayload['DocDtls']['Dt'],
            'customer_gstin'  => $invoicePayload['BuyerDtls']['Gstin'] ?? null,
            'customer_email'  => $this->option('email'),
            'request_payload' => json_encode($invoicePayload),
            'status'          => 'pending',
        ]);

        try {
            $response = $gstzenService->generateIRN($invoicePayload);

            $this->info('GSTZen response:');
            $this->line(json_encode($response, JSON_PRETTY_PRINT));

            $einvoice->update([
                'response_payload' => json_encode($response),
                'irn'              => $response['Irn'] ?? null,
                'ack_no'           => $response['AckNo'] ?? null,
                'ack_date'         => $response['AckDt'] ?? null,
                'signed_invoice'   => $response['SignedInvoice'] ?? null,
                'signed_qr_code'   => $response['SignedQRCode'] ?? null,
                'status'           => 'irn_generated',
            ]);

            $pdfPath = $pdfBuilder->build($invoicePayload, $response);
            $this->info("PDF generated at: {$pdfPath}");

            $einvoice->update([
                'pdf_path' => $pdfPath,
                'status'   => 'pdf_generated',
            ]);

            $this->info("Saved to einvoices table with id: {$einvoice->id}");

            $customerEmail = $this->option('email');

            if ($customerEmail) {
                \Illuminate\Support\Facades\Mail::to($customerEmail)->send(
                    new \App\Mail\EInvoiceMail($einvoice->invoice_no, $pdfPath)
                );

                $einvoice->update([
                    'status'     => 'emailed',
                    'emailed_at' => now(),
                ]);

                $this->info("E-invoice emailed to: {$customerEmail}");
            } else {
                $this->warn('No --email option given, skipping email step.');
            }
        } catch (\Throwable $e) {
            $einvoice->update([
                'status'        => 'failed',
                'error_message' => $e->getMessage(),
            ]);

            $this->error('Failed: ' . $e->getMessage());
        }
    }
}