<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Tax Invoice · Clean Edge</title>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
  <style>
    /* ── zero page margin / padding reset ── */
    * {
      margin: 0;
      padding: 0;
      box-sizing: border-box;
    }
    @page {
      margin: 0;
      size: auto;
    }
    body {
      background: #f8fafd;
      font-family: 'Inter', 'Segoe UI', Roboto, system-ui, sans-serif;
      display: flex;
      justify-content: center;
      align-items: flex-start;
      min-height: 100vh;
      padding: 0;
      margin: 0;
      color: #1e293b;
    }

    .invoice-wrapper {
      width: 100%;
      max-width: 1280px;
      background: white;
      padding: 0;
      margin: 0 auto;
      box-shadow: none;
    }

    .outer-box {
      border: 1px solid #cad5e6;
      border-radius: 0;
      padding: 12px 14px;
      background: #ffffff;
      margin: 0;
    }

    /* top note removed – no "ORIGINAL FOR RECIPIENT" */

    .invoice-title {
      font-size: 24px;
      font-weight: 700;
      letter-spacing: -0.3px;
      color: #0b2b4a;
      line-height: 1.2;
    }
    .company-line {
      font-size: 11px;
      color: #1f3a5a;
      margin-top: 1px;
      line-height: 1.4;
    }
    .bold { font-weight: 700; }
    .center { text-align: center; }
    .right { text-align: right; }
    .left { text-align: left; }

    /* table reset – compact */
    table {
      width: 100%;
      border-collapse: collapse;
      table-layout: fixed;
      font-size: 10.5px;
    }
    td, th {
      padding: 4px 5px;
      vertical-align: middle;
      word-wrap: break-word;
      overflow-wrap: break-word;
    }
    .bordered td, .bordered th {
      border: 1px solid #c8d5e8;
    }
    .no-border td, .no-border th { border: none; }

    /* logo & qr – QR size increased */
    .logo-box {
      width: 90px;
      height: 64px;
      border: 1px dashed #a0b8d0;
      background: #f0f4fb;
      border-radius: 12px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 18px;
      color: #4f6f8f;
      margin: 0 auto;
    }
    .logo-box img {
      max-width: 90px;
      max-height: 64px;
      object-fit: contain;
    }
    .qr-box img {
      width: 140px;        /* increased from 96px */
      height: 140px;       /* increased from 96px */
      border-radius: 0px;
      background: #f8faff;
      padding: 3px;
    }

    /* section headers */
    .section-header {
      background: #eef4fa;
      font-weight: 700;
      font-size: 11px;
      letter-spacing: 0.2px;
      color: #1a3857;
      padding: 5px 4px;
    }
    .gstin-irn {
      background: #f4f8fe;
      font-size: 11.5px;
      padding: 5px 10px;
      color: #0b2b4a;
    }
    .gstin-irn strong { font-weight: 700; margin-right: 4px; }

    /* items table */
    .items-table th {
      background: #e9f0f8;
      font-size: 8px;
      font-weight: 700;
      text-align: center;
      padding: 4px 2px;
      color: #1f3a5a;
      border-bottom: 2px solid #b0c4dc;
    }
    .items-table td {
      font-size: 8.5px;
      padding: 4px 3px;
      border-bottom: 1px solid #e0e8f2;
    }
    .items-table tr:last-child td {
      border-bottom: 1px solid #b0c4dc;
    }

    .label-cell { width: 40%; }
    .fw-600 { font-weight: 600; }
    .fw-700 { font-weight: 700; }

    .amount-words {
      background: #f7faff;
      padding: 4px 14px;
      border-radius: 30px;
      font-weight: 500;
      color: #1a3857;
      display: inline-block;
    }

    @media (max-width: 700px) {
      .outer-box { padding: 6px 6px; }
      td, th { padding: 3px 2px; font-size: 7.5px; }
      .qr-box img { width: 100px; height: 100px; }  /* still larger on mobile */
      .invoice-title { font-size: 18px; }
      .logo-box { width: 70px; height: 50px; }
    }
  </style>
</head>
<body>
<div class="invoice-wrapper">
  <div class="outer-box">

    <!-- HEADER: Logo + Title + QR (no top note) -->
    <table class="no-border" style="margin-bottom: 4px;">
      <tr>
        <td style="width: 16%;" class="center logo-cell">
          @if (!empty($company['logo_path']) && file_exists($company['logo_path']))
            <img src="{{ $company['logo_path'] }}" alt="Logo" style="max-width:90px; max-height:64px; border-radius: 12px;">
          @else
            <div class="logo-box"><i class="fas fa-building" style="margin-right: 4px;"></i> Logo</div>
          @endif
        </td>
        <td style="width: 58%; padding-left: 4px;">
          <div class="invoice-title">TAX INVOICE</div>
          <div class="company-line bold" style="font-size: 14px; color:#0b2b4a;">{{ $company['legal_name'] ?? 'Company Name' }}</div>
          @if (!empty($company['registered_office']))
            <div class="company-line"><i class="fas fa-map-pin" style="width:14px;"></i> {{ $company['registered_office'] }}</div>
          @endif
          @if (!empty($company['tel_no']))
            <div class="company-line"><i class="fas fa-phone-alt" style="width:14px;"></i> {{ $company['tel_no'] }}</div>
          @endif
          @if (!empty($company['cin']))
            <div class="company-line"><i class="fas fa-id-card" style="width:14px;"></i> CIN: {{ $company['cin'] }}</div>
          @endif
          @if (!empty($company['gstin']))
            <div class="company-line"><i class="fas fa-certificate" style="width:14px;"></i> GST: {{ $company['gstin'] }}</div>
          @endif
        </td>
        <td style="width: 26%;" class="qr-box">
          @if ($qrCode)
            <img src="{{ $qrCode }}" alt="QR Code">
          @else
            <div class="logo-box" style="height:100px; width:100px; background:#eef4fa; font-size:14px;">QR</div>
          @endif
        </td>
      </tr>
    </table>

    <!-- IRN row -->
    <table class="bordered" style="margin-bottom: 3px;">
      <tr><td colspan="16" class="gstin-irn">
        <i class="fas fa-qrcode" style="margin-right: 6px;"></i>
        <strong>IRN:</strong> {{ $gstzen['Irn'] ?? '—' }}
      </td></tr>
    </table>

    <!-- Invoice meta grid (2 columns) -->
    <table class="bordered" style="margin-bottom: 3px;">
      <tr>
        <td class="label-cell"><strong><i class="fas fa-arrow-right" style="margin-right: 4px;"></i>Reverse Charge:</strong>
          {{ ($invoice['TranDtls']['RegRev'] ?? 'N') === 'Y' ? 'Yes' : 'No' }}
        </td>
        <td><strong><i class="fas fa-truck" style="margin-right: 4px;"></i>Transport Mode:</strong> {{ $invoice['EwbDtls']['TransMode'] ?? '—' }}</td>
      </tr>
      <tr>
        <td><strong><i class="fas fa-hashtag" style="margin-right: 4px;"></i>Invoice Serial:</strong> {{ $invoice['DocDtls']['No'] ?? '—' }}</td>
        <td><strong><i class="fas fa-car" style="margin-right: 4px;"></i>Veh. No:</strong> {{ $invoice['EwbDtls']['VehNo'] ?? '—' }}</td>
      </tr>
      <tr>
        <td><strong><i class="fas fa-calendar-alt" style="margin-right: 4px;"></i>Invoice Date:</strong> {{ $invoice['DocDtls']['Dt'] ?? '—' }}</td>
        <td><strong><i class="fas fa-clock" style="margin-right: 4px;"></i>Supply Date:</strong> {{ $invoice['EwbDtls']['TransDocDt'] ?? '—' }}</td>
      </tr>
      <tr>
        <td><strong><i class="fas fa-dollar-sign" style="margin-right: 4px;"></i>Currency:</strong> INR</td>
        <td><strong><i class="fas fa-map-marker-alt" style="margin-right: 4px;"></i>Place of Supply:</strong>
          {{ \App\Services\GSTZen\GstStateCodes::name($invoice['BuyerDtls']['Pos'] ?? null) }}
        </td>
      </tr>
    </table>

    <!-- Receiver / Sender (Bill To / From) -->
    <table class="bordered" style="margin-bottom: 3px;">
      <tr>
        <td colspan="8" class="section-header"><i class="fas fa-user-check" style="margin-right: 5px;"></i>Details of Receiver (Bill To)</td>
        <td colspan="8" class="section-header"><i class="fas fa-user-tie" style="margin-right: 5px;"></i>Details of Sender (Bill From)</td>
      </tr>
      <tr>
        <td colspan="8" style="background:#fafcff; padding:4px 6px;">
          <div><span class="fw-600">Name:</span> {{ $invoice['BuyerDtls']['LglNm'] ?? '—' }}</div>
          <div><span class="fw-600">Address:</span> {{ $invoice['BuyerDtls']['Addr1'] ?? '' }}, {{ $invoice['BuyerDtls']['Loc'] ?? '' }}</div>
          <div><span class="fw-600">State:</span> {{ \App\Services\GSTZen\GstStateCodes::name($invoice['BuyerDtls']['Stcd'] ?? null) }} ({{ $invoice['BuyerDtls']['Stcd'] ?? '' }})</div>
          <div><span class="fw-600">GSTIN:</span> {{ $invoice['BuyerDtls']['Gstin'] ?? '—' }}</div>
        </td>
        <td colspan="8" style="background:#fafcff; padding:4px 6px;">
          <div><span class="fw-600">Name:</span> {{ $invoice['SellerDtls']['LglNm'] ?? '—' }}</div>
          <div><span class="fw-600">Address:</span> {{ $invoice['SellerDtls']['Addr1'] ?? '' }}, {{ $invoice['SellerDtls']['Loc'] ?? '' }}</div>
          <div><span class="fw-600">State:</span> {{ \App\Services\GSTZen\GstStateCodes::name($invoice['SellerDtls']['Stcd'] ?? null) }} ({{ $invoice['SellerDtls']['Stcd'] ?? '' }})</div>
          <div><span class="fw-600">GSTIN:</span> {{ $invoice['SellerDtls']['Gstin'] ?? '—' }}</div>
        </td>
      </tr>
    </table>

    <!-- ITEMS TABLE (16 columns) -->
    <table class="bordered items-table" style="margin-bottom: 2px;">
      <colgroup>
        <col style="width:3%"><col style="width:14%"><col style="width:8%"><col style="width:6%">
        <col style="width:5%"><col style="width:5%"><col style="width:6%"><col style="width:7%">
        <col style="width:5%"><col style="width:7%"><col style="width:4%"><col style="width:6%">
        <col style="width:4%"><col style="width:6%"><col style="width:4%"><col style="width:6%">
      </colgroup>
      <thead>
        <tr>
          <th rowspan="2">S.No</th><th rowspan="2">Description</th><th rowspan="2">Item Code</th><th rowspan="2">HSN</th>
          <th rowspan="2">QTY</th><th rowspan="2">UOM</th><th rowspan="2">Rate</th><th rowspan="2">Total</th>
          <th rowspan="2">Disc</th><th rowspan="2">Taxable Val</th>
          <th colspan="2">CGST</th><th colspan="2">SGST</th><th colspan="2">IGST</th>
        </tr>
        <tr><th>Rate%</th><th>Amt</th><th>Rate%</th><th>Amt</th><th>Rate%</th><th>Amt</th></tr>
      </thead>
      <tbody>
        @php
          $totQty = 0; $totAmt = 0; $totAss = 0;
          $totCgst = 0; $totSgst = 0; $totIgst = 0;
        @endphp
        @foreach ($invoice['ItemList'] as $item)
          @php
            $isIgst = ($item['IgstAmt'] ?? 0) > 0;
            $cgstRate = $isIgst ? 0 : (($item['GstRt'] ?? 0) / 2);
            $sgstRate = $isIgst ? 0 : (($item['GstRt'] ?? 0) / 2);
            $igstRate = $isIgst ? ($item['GstRt'] ?? 0) : 0;
            $totQty += $item['Qty'] ?? 0;
            $totAmt += $item['TotAmt'] ?? 0;
            $totAss += $item['AssAmt'] ?? 0;
            $totCgst += $item['CgstAmt'] ?? 0;
            $totSgst += $item['SgstAmt'] ?? 0;
            $totIgst += $item['IgstAmt'] ?? 0;
          @endphp
          <tr>
            <td class="center">{{ $item['SlNo'] }}</td>
            <td>{{ $item['PrdDesc'] }}</td>
            <td>{{ $item['ItemCd'] ?? $item['PrdDesc'] }}</td>
            <td class="center">{{ $item['HsnCd'] }}</td>
            <td class="right">{{ number_format($item['Qty'], 2) }}</td>
            <td class="center">{{ $item['Unit'] ?? '' }}</td>
            <td class="right">{{ number_format($item['UnitPrice'], 2) }}</td>
            <td class="right">{{ number_format($item['TotAmt'], 2) }}</td>
            <td class="right">{{ number_format($item['Discount'] ?? 0, 2) }}</td>
            <td class="right">{{ number_format($item['AssAmt'], 2) }}</td>
            <td class="right">{{ number_format($cgstRate, 2) }}%</td>
            <td class="right">{{ number_format($item['CgstAmt'] ?? 0, 2) }}</td>
            <td class="right">{{ number_format($sgstRate, 2) }}%</td>
            <td class="right">{{ number_format($item['SgstAmt'] ?? 0, 2) }}</td>
            <td class="right">{{ number_format($igstRate, 2) }}%</td>
            <td class="right">{{ number_format($item['IgstAmt'] ?? 0, 2) }}</td>
          </tr>
        @endforeach
        <!-- LINE TOTAL -->
        <tr class="fw-600" style="background:#f4f9ff;">
          <td colspan="4" class="right">Line Total:</td>
          <td class="right">{{ number_format($totQty, 2) }}</td><td></td><td></td>
          <td class="right">{{ number_format($totAmt, 2) }}</td><td></td>
          <td class="right">{{ number_format($totAss, 2) }}</td><td></td>
          <td class="right">{{ number_format($totCgst, 2) }}</td><td></td>
          <td class="right">{{ number_format($totSgst, 2) }}</td><td></td>
          <td class="right">{{ number_format($totIgst, 2) }}</td>
        </tr>
        <!-- GRAND TOTAL -->
        <tr class="fw-700" style="background:#e3ecf7; font-size:10.5px;">
          <td colspan="15" class="right" style="border-top: 2px solid #a0b8d0;">Total Invoice Value</td>
          <td class="right" style="border-top: 2px solid #a0b8d0;">₹{{ number_format($invoice['ValDtls']['TotInvVal'], 2) }}</td>
        </tr>
      </tbody>
    </table>

    <!-- AMOUNT IN WORDS -->
    <table class="bordered" style="margin-bottom: 3px;">
      <tr><td colspan="16" class="gstin-irn">
        <i class="fas fa-qrcode" style="margin-right: 6px;"></i>
        <strong>Amount in Words:</strong> {{ $amountInWords ?? '—' }}
      </td></tr>
    </table>
    <!-- CHARGES (Freight, Loading, Insurance, Other) -->
    <table class="bordered" style="margin-bottom: 3px;">
      <colgroup><col style="width:50%"><col style="width:30%"><col style="width:20%"></colgroup>
      <tr><td><i class="fas fa-ship" style="margin-right: 6px;"></i>Freight Charges</td><td class="right">—</td></tr>
      <tr><td><i class="fas fa-boxes" style="margin-right: 6px;"></i>Loading & Packaging</td><td class="right">—</td></tr>
      <tr><td><i class="fas fa-shield-alt" style="margin-right: 6px;"></i>Insurance Charges</td><td class="right">—</td></tr>
      <tr><td><i class="fas fa-plus-circle" style="margin-right: 6px;"></i>Other Charges</td><td class="right">{{ number_format($invoice['ValDtls']['OthChrg'] ?? 0, 2) }}</td></tr>
      <tr class="fw-700" style="background:#eef4fa;">
        <td><i class="fas fa-file-invoice-dollar" style="margin-right: 6px;"></i>Invoice Total</td>
        <td class="right">{{ number_format($invoice['ValDtls']['TotInvVal'], 2) }}</td>
      </tr>
    </table>

    <!-- Order Reference -->
    <table class="bordered" style="margin-bottom: 3px;">
      <tr><td><i class="fas fa-tag" style="margin-right: 6px;"></i><strong>Order Reference:</strong> {{ $invoice['DocDtls']['No'] ?? '—' }}</td></tr>
    </table>

    <!-- TERMS & SIGNATORY -->
    <table class="bordered" style="margin-top: 3px;">
      <tr>
        <td style="width:50%;" class="section-header"><i class="fas fa-gavel" style="margin-right: 5px;"></i>Terms & Conditions</td>
        <td style="width:50%;" class="section-header"><i class="fas fa-pen-fancy" style="margin-right: 5px;"></i>{{ $company['legal_name'] ?? 'Company' }}</td>
      </tr>
      <tr>
        <td style="padding: 6px 8px; font-size: 9.5px; background:#fafcff;">
          <ul style="margin:0; padding-left:16px; list-style:disc;">
            <li>Goods once sold will not be taken back or exchanged.</li>
            <li>Subject to jurisdiction of local courts.</li>
          </ul>
        </td>
        <td class="center" style="padding: 8px 4px; background:#fafcff;">
          <div style="margin: 12px 0 6px;">Authorized Signatory</div>
          <div style="border-top: 2px solid #1a3857; width:60%; margin: 0 auto; padding-top: 4px;"></div>
        </td>
      </tr>
    </table>

  </div> <!-- outer-box -->
</div> <!-- invoice-wrapper -->
</body>
</html>