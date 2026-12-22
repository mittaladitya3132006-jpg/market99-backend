<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessEInvoiceJob;
use App\Models\Einvoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response as FileResponse;

class EInvoiceController extends Controller
{
    /**
     * Trigger e-invoice generation + email for a B2B bill.
     * Expects the full invoice JSON (as per GSTZen schema) + customer email.
     */
    public function generate(Request $request)
    {
        $request->validate([
            'invoice'                       => 'required|array',
            'invoice.DocDtls.No'            => 'required|string',
            'invoice.DocDtls.Dt'             => 'required|string',
            'invoice.BuyerDtls.Gstin'       => 'nullable|string',
            'customer_email'                 => 'required|email',
            'bill_id'                         => 'nullable|integer',
        ]);

        $invoicePayload = $request->input('invoice');

        // Avoid duplicate IRN generation for the same invoice number
        $existing = Einvoice::where('invoice_no', $invoicePayload['DocDtls']['No'])
            ->whereIn('status', ['irn_generated', 'pdf_generated', 'emailed'])
            ->first();

        if ($existing) {
            return response()->json([
                'message'  => 'E-invoice already generated for this invoice number.',
                'einvoice' => $existing,
            ], 409);
        }

        $einvoice = Einvoice::create([
            'bill_id'          => $request->input('bill_id'),
            'invoice_no'       => $invoicePayload['DocDtls']['No'],
            'invoice_date'     => $invoicePayload['DocDtls']['Dt'],
            'customer_gstin'   => $invoicePayload['BuyerDtls']['Gstin'] ?? null,
            'customer_email'   => $request->input('customer_email'),
            'request_payload'  => json_encode($invoicePayload),
            'status'           => 'pending',
            'created_by'       => auth()->id(),
        ]);

        ProcessEInvoiceJob::dispatch($einvoice->id);

        return response()->json([
            'message'     => 'E-invoice generation queued successfully.',
            'einvoice_id' => $einvoice->id,
            'status'      => $einvoice->status,
        ]);
    }

    /**
     * Check status of an e-invoice (poll this from POS UI while job runs).
     */
    public function status(int $id)
    {
        $einvoice = Einvoice::findOrFail($id);

        return response()->json([
            'einvoice_id'  => $einvoice->id,
            'invoice_no'   => $einvoice->invoice_no,
            'status'       => $einvoice->status,
            'irn'          => $einvoice->irn,
            'ack_no'       => $einvoice->ack_no,
            'ack_date'     => $einvoice->ack_date,
            'pdf_path'     => $einvoice->pdf_path,
            'error_message'=> $einvoice->error_message,
            'emailed_at'   => $einvoice->emailed_at,
        ]);
    }

    /**
     * Download the generated e-invoice PDF.
     */
    public function downloadPdf(int $id)
    {
        $einvoice = Einvoice::findOrFail($id);

        if (!$einvoice->pdf_path || !file_exists($einvoice->pdf_path)) {
            return response()->json(['message' => 'PDF not generated yet.'], 404);
        }

        return FileResponse::download(
            $einvoice->pdf_path,
            "Invoice_{$einvoice->invoice_no}.pdf"
        );
    }
}