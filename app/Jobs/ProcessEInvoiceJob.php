<?php

namespace App\Jobs;

use App\Mail\EInvoiceMail;
use App\Models\Einvoice;
use App\Services\GSTZen\EInvoicePdfBuilder;
use App\Services\GSTZen\GSTZenEInvoiceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class ProcessEInvoiceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $backoff = 30; // seconds between retries

    protected int $einvoiceId;

    public function __construct(int $einvoiceId)
    {
        $this->einvoiceId = $einvoiceId;
    }

    public function handle(GSTZenEInvoiceService $gstzenService, EInvoicePdfBuilder $pdfBuilder)
    {
        $einvoice = Einvoice::findOrFail($this->einvoiceId);
        $invoicePayload = json_decode($einvoice->request_payload, true);

        try {
            // 1. Generate IRN via GSTZen
            $gstzenResponse = $gstzenService->generateIRN($invoicePayload);

            $einvoice->update([
                'response_payload' => json_encode($gstzenResponse),
                'irn'               => $gstzenResponse['Irn'] ?? null,
                'ack_no'            => $gstzenResponse['AckNo'] ?? null,
                'ack_date'          => $gstzenResponse['AckDt'] ?? null,
                'signed_invoice'    => $gstzenResponse['SignedInvoice'] ?? null,
                'signed_qr_code'    => $gstzenResponse['SignedQRCode'] ?? null,
                'status'            => 'irn_generated',
            ]);

            // 2. Build PDF with IRN + QR code embedded
            $pdfPath = $pdfBuilder->build($invoicePayload, $gstzenResponse);

            $einvoice->update([
                'pdf_path' => $pdfPath,
                'status'   => 'pdf_generated',
            ]);

            // 3. Email PDF to customer
            Mail::to($einvoice->customer_email)->send(
                new EInvoiceMail($einvoice->invoice_no, $pdfPath)
            );

            $einvoice->update([
                'status'      => 'emailed',
                'emailed_at'  => now(),
            ]);

            Log::info('E-invoice processed successfully', [
                'einvoice_id' => $einvoice->id,
                'invoice_no'  => $einvoice->invoice_no,
                'irn'         => $einvoice->irn,
            ]);
        } catch (\Throwable $e) {
            $einvoice->update([
                'status'        => 'failed',
                'error_message' => $e->getMessage(),
            ]);

            throw $e; // let the queue's retry/failed() mechanism handle it
        }
    }

    public function failed(\Throwable $exception)
    {
        Einvoice::where('id', $this->einvoiceId)->update([
            'status'        => 'failed',
            'error_message' => $exception->getMessage(),
        ]);

        Log::error('E-invoice job failed permanently', [
            'einvoice_id' => $this->einvoiceId,
            'error'       => $exception->getMessage(),
        ]);
    }
}