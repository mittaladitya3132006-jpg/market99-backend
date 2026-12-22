<?php

namespace App\Services\GSTZen;

use Barryvdh\DomPDF\Facade\Pdf;

class EInvoicePdfBuilder
{
    /**
     * @param array $invoicePayload  Original invoice JSON (SellerDtls, BuyerDtls, ItemList, ValDtls etc.)
     * @param array $gstzenResponse  Response from GSTZen (Irn, AckNo, AckDt, SignedQRCode etc.)
     * @return string  Absolute path to generated PDF
     */
    public function build(array $invoicePayload, array $gstzenResponse): string
    {
        $qrCodeDataUri = $this->extractQrCodeImage($gstzenResponse);
        $amountInWords = AmountToWordsConverter::convert((float) $invoicePayload['ValDtls']['TotInvVal']);
        $company = config('company');

        $pdf = Pdf::loadView('pdf.einvoice', [
            'invoice'       => $invoicePayload,
            'gstzen'        => $gstzenResponse,
            'qrCode'        => $qrCodeDataUri,
            'amountInWords' => $amountInWords,
            'company'       => $company,
        ]);

        $fileName = 'einvoice_' . str_replace('/', '-', $invoicePayload['DocDtls']['No']) . '.pdf';
        $path = storage_path('app/einvoices/' . $fileName);

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        $pdf->save($path);

        return $path;
    }

    /**
     * GSTZen usually returns either a ready QR image (base64 png)
     * or a raw QR string that needs to be turned into an image.
     *
     * We generate as SVG (not PNG) to avoid requiring the Imagick PHP
     * extension, which is a pain to install on Windows.
     *
     * @return string|null  A ready-to-use data URI for <img src="...">
     */
    protected function extractQrCodeImage(array $gstzenResponse): ?string
    {
        // Case 1: GSTZen already gives a ready base64 PNG image
        if (!empty($gstzenResponse['QrCodeImage'])) {
            return 'data:image/png;base64,' . $gstzenResponse['QrCodeImage'];
        }

        // Case 2: GSTZen gives raw signed QR string -> generate SVG ourselves
        if (!empty($gstzenResponse['SignedQRCode'])) {
            $qrString = $gstzenResponse['SignedQRCode'];

            $svg = \SimpleSoftwareIO\QrCode\Facades\QrCode::format('svg')
                ->size(200)
                ->generate($qrString);

            return 'data:image/svg+xml;base64,' . base64_encode($svg);
        }

        return null;
    }
}