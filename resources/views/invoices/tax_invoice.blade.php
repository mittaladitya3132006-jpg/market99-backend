<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8"/>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Tax Invoice - {{ $invoice->invoice_no }}</title>
    <style>
        * { margin:0; padding:0; box-sizing:border-box; }
        body {
            font-family: sans-serif;
            font-size: 9.3px;
            color: #000;
            background: #fff;
            width: 100%;
        }
        .page {
            width: 100%;
            padding: 0;
        }

        table { border-collapse: collapse; }
        td, th {
            word-wrap: break-word;
            overflow-wrap: break-word;
            word-break: break-word;
        }
        .nowrap { white-space: nowrap; }



        /* ── OUTER WRAPPER ── */
        .outer { width:100%; border:1.5px solid #000; }

        /* ── VERSION BAR ── */
        .ver-bar {
            width:100%;
        }
        .ver-bar td {
            font-size:11.5px;
            padding:1px 4px;
            border-bottom:1px solid #000;
        }

        /* ── TITLE ── */
        .title-block { text-align:center; border-bottom:1px solid #000; padding:2px 0; }
        .title-block .t1 { font-size:12px; font-weight:bold; letter-spacing:1px; }
        .title-block .t2 { font-size:12px; font-weight:bold; }
        .title-block .t3 { font-size:12px; }
        .title-block .t4 { font-size:11.5px; }

        /* ── TOP META TABLE (IRN / GSTIN) ── */
        .meta-top { width:100%; border-bottom:1px solid #000; }
        .meta-top td { font-size:11.5px; padding:2px 4px; vertical-align:middle; }
        .meta-top .cell-irn { width:10%; border-right:1px solid #000; font-weight:bold; }
        .meta-top .cell-ack { width:15%; border-right:1px solid #000; }
        .meta-top .cell-ackdate { width:15%; border-right:1px solid #000; }
        .meta-top .cell-supply { width:20%; border-right:1px solid #000; font-weight:bold; }
        .meta-top .cell-gstin { width:12%; font-weight:bold; }
        .meta-top .cell-gstin-val { width:28%; }

        /* ── GSTIN ROW ── */
        .gstin-row { width:100%; border-bottom:1px solid #000; }
        .gstin-row td { font-size:11.5px; padding:2px 4px; vertical-align:middle; }

        /* ── EWAY ROW ── */
        .eway-row { width:100%; border-bottom:1px solid #000; }
        .eway-row td { font-size:11.5px; padding:2px 4px; }

        /* ── INVOICE META ── */
        .inv-meta { width:100%; border-bottom:1px solid #000; }
        .inv-meta td { font-size:12px; padding:2px 4px; font-weight:bold; }
        .inv-meta .right-cell { border-left:1px solid #000; }

        /* ── PARTY SECTION ── */
        .party-section { width:100%; border-bottom:1px solid #000; }
        .party-head td {
            font-size:11.5px;
            font-weight:bold;
            background-color:#00bcd4;
            color:#000;
            padding:3px 4px;
            text-align:center;
            border-bottom:1px solid #000;
        }
        .party-head td:first-child { border-right:1px solid #000; }
        .party-body td {
            font-size:11.5px;
            padding:2px 4px;
            vertical-align:top;
            width:50%;
            line-height:1.5;
            border-right:1px solid #000;
        }

        .party-body td:first-child { border-right:1px solid #000; }

        /* ── ITEMS TABLE ── */
        .items-section { width:100%; border-bottom:1px solid #000; }
        .items-table { width:100%; table-layout:fixed; }
        .items-table th {
            font-size:11px;
            font-weight:bold;
            text-align:center;
            padding:2px 1px;
            border:1px solid #000;
            background:#fff;
            line-height:1.3;
            word-wrap:break-word;
        }
        .items-table td {
            font-size:10.2px;
            font-family: sans-serif;
            word-break: break-word;
            padding:2px 1px;

            border:1px solid #999;
            text-align:center;
            vertical-align:top;
            word-wrap:break-word;
            line-height:1.3;
        }
        .items-table td.tl { text-align:left; padding-left:2px; }
        .items-table .grand-row td {
            font-weight:bold;
            border-top:1.5px solid #000;
            font-size:11.5px;
        }

        /* ── TOTALS SECTION ── */
        .totals-section { width:100%; border-bottom:1px solid #000; }
        .totals-left {
            width:55%;
            vertical-align:top;
            padding:4px 6px;
            border-right:1px solid #000;
            font-size:12px;
        }
        .totals-left .words-head { font-weight:bold; font-size:11.5px; margin-bottom:3px; }
        .totals-right { width:45%; vertical-align:top; padding:0; }
        .totals-right table { width:100%; }
        .totals-right table td { font-size:12px; padding:1px 5px; border-bottom:1px solid #eee; }
        .totals-right table td:first-child { text-align:left; }
        .totals-right table td:last-child { text-align:right; font-weight:bold; }
        .totals-right .inv-total-row td {
            font-weight:bold;
            font-size:12px;
            border-top:2px solid #000;
            border-bottom:none;
            background:#f9f9f9;
        }

        /* ── REVERSE CHARGE ── */
        .rev-charge { font-size:12px; font-weight:bold; padding:2px 4px; border-bottom:1px solid #000; }

        /* ── REMARKS ── */
        .remarks-row { font-size:12px; padding:2px 4px; border-bottom:1px solid #000; min-height:14px; }

        /* ── FOOTER ── */
        .footer-section { width:100%; border-bottom:1px solid #000; }
        .footer-left {
            width:72%;
            vertical-align:top;
            padding:3px 5px;
            font-size:11.5px;
            line-height:1.6;
            border-right:1px solid #000;
        }
        .footer-right {
            width:28%;
            vertical-align:top;
            padding:3px 5px;
            font-size:11.5px;
            text-align:right;
            line-height:1.8;
        }

        /* ── TAX SUMMARY ── */
        .tax-summary { width:100%; }
        .tax-head-row td {
            font-size:12px;
            font-weight:bold;
            padding:2px 4px;
            border:1px solid #000;
            background:#fff;
        }
        .tax-summary th {
            font-size:11.5px;
            font-weight:bold;
            text-align:center;
            padding:2px 3px;
            border:1px solid #000;
            background:#fff;
        }
        .tax-summary td {
            font-size:11.5px;
            text-align:center;
            padding:2px 3px;
            border:1px solid #ccc;
        }
        .tax-summary .grand-row td {
            font-weight:bold;
            border-top:1.5px solid #000;
        }
        .tax-sign-td {
            vertical-align:top;
            padding:3px 6px;
            font-size:11.5px;
            text-align:right;
            border-left:1px solid #000;
            line-height:2;
        }

        .bold { font-weight:bold; }
        .tr { text-align:right; }
        .tc { text-align:center; }
    </style>
</head>
<body>
    <div class="page">
<table class="outer" style="page-break-inside:avoid;"> 


{{-- ── VERSION BAR ── --}}
<tr>
    <td>
        <table class="ver-bar" style="width:100%">
            <tr>
                <td style="font-weight:bold;">VERSON:1.1</td>
                <td style="text-align:right;">1 of 1</td>
            </tr>
        </table>
    </td>
</tr>

{{-- ── TITLE BLOCK ── --}}
<tr>
    <td class="title-block">
        <div class="t1">TAX INVOICE</div>
        <div class="t2">{{ strtoupper($branch->accnt_name) }}</div>
        <div class="t3">{{ strtoupper($branch->address) }}</div>
        <div class="t4">
            Contact No: {{ $branch->branch_phone_number }}
            @if($branch->mobile_no && $branch->mobile_no != $branch->branch_phone_number)
                {{ $branch->mobile_no }}
            @endif
            &nbsp; Email- warehouse@market99.com
        </div>
        <div class="t4"><span class="bold">Regd Office</span> : D-153, Okhla Industrial Area, Phase-I, New Delhi-110020</div>
    </td>
</tr>

{{-- ── IRN / ACK / SUPPLY TYPE ROW ── --}}
<tr>
    <td style="border-bottom:1px solid #000;">
        <table style="width:100%; border-collapse:collapse;">
            <tr>
                <td style="width:6%; border-right:1px solid #000; padding:2px 4px; font-weight:bold; font-size:11.5px;">IRN</td>
                <td style="width:20%; border-right:1px solid #000; padding:2px 4px; font-size:11.5px;"></td>
                <td style="width:8%; border-right:1px solid #000; padding:2px 4px; font-weight:bold; font-size:11.5px;">ACK NO.</td>
                <td style="width:20%; border-right:1px solid #000; padding:2px 4px; font-size:11.5px;"></td>
                <td style="width:8%; border-right:1px solid #000; padding:2px 4px; font-weight:bold; font-size:11.5px;">ACK DATE</td>
                <td style="width:18%; border-right:1px solid #000; padding:2px 4px; font-size:11.5px;"></td>
                <td style="width:20%; padding:2px 4px; font-weight:bold; font-size:11.5px; text-align:right;">SUPPLY TYPE : B2B</td>
            </tr>
        </table>
    </td>
</tr>

{{-- ── GSTIN ROW ── --}}
<tr>
    <td style="border-bottom:1px solid #000;">
        <table style="width:100%; border-collapse:collapse;">
            <tr>
                <td style="width:12%; border-right:1px solid #000; padding:2px 4px; font-weight:bold; font-size:11.5px;">GSTIN No.</td>
                <td style="width:25%; border-right:1px solid #000; padding:2px 4px; font-size:11.5px;">{{ $branch->gst_number }}</td>
                <td style="width:20%; border-right:1px solid #000; padding:2px 4px; font-size:11.5px; text-align:center;">
                    TAX IS PAYABLE ON<br/>REVERSE CHARGE
                </td>
                <td style="width:8%; border-right:1px solid #000; padding:2px 4px; font-size:11.5px; text-align:center;">: (NO)</td>
                <td style="width:8%; border-right:1px solid #000; padding:2px 4px; font-weight:bold; font-size:11.5px;">CIN NO:</td>
                <td style="width:27%; padding:2px 4px; font-size:11.5px;">U18204DL2008PTC175779</td>
            </tr>
        </table>
    </td>
</tr>

{{-- ── EWAY ROW ── --}}
<tr>
    <td style="border-bottom:1px solid #000;">
        <table style="width:100%; border-collapse:collapse;">
            <tr>
                <td style="width:12%; border-right:1px solid #000; padding:2px 4px; font-weight:bold; font-size:11.5px;">EWay Bill No</td>
                <td style="width:25%; border-right:1px solid #000; padding:2px 4px; font-size:11.5px;"></td>
                <td style="width:20%; border-right:1px solid #000; padding:2px 4px; font-weight:bold; font-size:11.5px;">TRANSPORTATION MODE</td>
                <td style="width:15%; border-right:1px solid #000; padding:2px 4px; font-size:11.5px;">By Road</td>
                <td style="width:8%; border-right:1px solid #000; padding:2px 4px; font-weight:bold; font-size:11.5px;">VEH NO.:</td>
                <td style="width:20%; padding:2px 4px; font-size:11.5px;"></td>
            </tr>
        </table>
    </td>
</tr>

{{-- ── INVOICE SERIAL / PLACE OF SUPPLY ── --}}
<tr>
    <td style="border-bottom:1px solid #000;">
        <table style="width:100%; border-collapse:collapse;">
            <tr>
                <td style="width:50%; border-right:1px solid #000; padding:2px 4px; font-size:12px;">
                    <span class="bold">INVOICE SERIAL NUMBER : </span>{{ $invoice->invoice_no }}
                    &nbsp;&nbsp;&nbsp;
                    <span class="bold">PLACE OF SUPPLY : </span>{{ strtoupper($branch->city) }}
                </td>
                <td style="width:50%; padding:2px 4px; font-size:12px;">
                    <span class="bold">INVOICE DATE : </span>
                    {{ \Carbon\Carbon::parse($invoice->pos_bill_saved_at)->format('d/m/Y') }}
                    &nbsp;&nbsp;
                    <span class="bold">DATE &amp; TIME OF SUPPLY : </span>
                    {{ \Carbon\Carbon::parse($invoice->pos_bill_saved_at)->format('d/m/y g:i:s A') }}
                </td>
            </tr>
        </table>
    </td>
</tr>

{{-- ── BILLED TO / SHIPPED TO ── --}}
<tr>
    <td style="border-bottom:1px solid #000;">
        <table class="party-section" style="border-collapse:collapse;">
            <tr class="party-head">
                <td style="width:50%;">DETAILS OF RECEIVER (BILLED TO)</td>
                <td style="width:50%;">DETAILS OF CONSIGNEE (SHIPPED TO)</td>
            </tr>
            <tr class="party-body">
                <td>
                    <span class="bold">{{ $branch->accnt_name }}</span><br/>
                    {{ $branch->address }}<br/>
                    {{ $branch->city }}, {{ $branch->state }}, {{ $branch->pin_code }}, {{ strtoupper($branch->city) }}, {{ $branch->pin_code }}<br/>
                    <span class="bold">STATE:</span> {{ strtoupper($branch->state) }}<br/>
                    <span class="bold">State Code:</span>{{ $branch->gst_state_code }}<br/>
                    <span class="bold">GST No.:</span>{{ $branch->gst_number }}<br/>
                    <span class="bold">Contact No:</span>
                </td>
                <td>
                    <span class="bold">{{ $branch->accnt_name }}</span><br/>
                    {{ $branch->address }}<br/>
                    {{ $branch->city }}, {{ $branch->state }}, {{ $branch->pin_code }}, {{ strtoupper($branch->city) }}, {{ $branch->pin_code }}<br/>
                    <span class="bold">STATE:</span> {{ strtoupper($branch->state) }}<br/>
                    <span class="bold">STATE CODE :</span> {{ $branch->gst_state_code }}<br/>
                    <span class="bold">GST NO.:</span>{{ $branch->gst_number }}<br/>
                    <span class="bold">Contact No:</span>
                </td>
            </tr>
        </table>
    </td>
</tr>

{{-- ── ITEMS TABLE ── --}}
@php
    $grandQty = $grandTaxable = $grandSgst = $grandCgst = $grandIgst = 0;
    $taxRegion = strtoupper($invoice->tax_region ?? $branch->tax_region ?? 'IGST');
    $isIgst = ($taxRegion === 'IGST');
@endphp
<tr>
    <td style="border-bottom:1px solid #000;">
        <table class="items-table">
            <colgroup>
                <col style="width:3%"/>
                <col style="width:9%"/>
                <col style="width:14%"/>
                <col style="width:6%"/>
                <col style="width:11%"/>
                <col style="width:4%"/>
                <col style="width:6%"/>
                <col style="width:7%"/>
                <col style="width:5%"/>
                <col style="width:7%"/>
                <col style="width:7%"/>
                <col style="width:7%"/>
                <col style="width:7%"/>
            </colgroup>
            <thead>
                <tr>
                    <th>SNo</th>
                    <th>DEPARTMENT</th>
                    <th>DESCRIPTION OF GOODS</th>
                    <th>HSN CODE</th>
                    <th>ITEM CODE</th>
                    <th>QTY</th>
                    <th>RATE</th>
                    <th>Taxable Value</th>
                    <th>GST TAX%</th>
                    <th>SGST TAX</th>
                    <th>CGST TAX</th>
                    <th>IGST TAX</th>
                    <th>NET AMOUNT</th>
                </tr>
            </thead>
            <tbody>
            @foreach($items as $i => $item)
                @php
                    $taxable = floatval($item->subtotal);
                    $taxPct  = floatval($item->tax_percent ?? 0);
                    if ($taxPct > 0) {
                        $taxAmt = round($taxable * $taxPct / (100 + $taxPct), 2);
                        $sgst = $isIgst ? 0 : round($taxAmt/2, 2);
                        $cgst = $isIgst ? 0 : round($taxAmt/2, 2);
                        $igst = $isIgst ? $taxAmt : 0;
                    } else {
                        $taxAmt = $sgst = $cgst = $igst = 0;
                    }
                    $grandQty     += floatval($item->qty);
                    $grandTaxable += $taxable;
                    $grandSgst    += $sgst;
                    $grandCgst    += $cgst;
                    $grandIgst    += $igst;
                @endphp
                <tr>
                    <td>{{ $i+1 }}</td>
                    <td class="tl">{{ $item->item_code }}</td>
                    <td class="tl">{{ $item->print_desc ?? $item->item_name }}</td>
                    <td></td>
                    <td>{{ $item->item_code }}</td>
                    <td>{{ number_format($item->qty,0) }}</td>
                    <td>{{ number_format($item->rate,2) }}</td>
                    <td>{{ number_format($taxable,2) }}</td>
                    <td>{{ $taxPct > 0 ? number_format($taxPct,2) : '.00' }}</td>
                    <td>{{ number_format($sgst,2) }}</td>
                    <td>{{ number_format($cgst,2) }}</td>
                    <td>{{ number_format($igst,2) }}</td>
                    <td>{{ number_format($taxable,2) }}</td>
                </tr>
            @endforeach
            <tr class="grand-row">
                <td colspan="5" style="text-align:right; padding-right:4px; font-weight:bold;">GRAND TOTAL</td>
                <td>{{ number_format($grandQty,0) }}</td>
                <td></td>
                <td>{{ number_format($grandTaxable,2) }}</td>
                <td></td>
                <td>{{ number_format($grandSgst,2) }}</td>
                <td>{{ number_format($grandCgst,2) }}</td>
                <td>{{ number_format($grandIgst,2) }}</td>
                <td></td>
            </tr>
            </tbody>
        </table>
    </td>
</tr>

{{-- ── INVOICE VALUE / TOTALS ── --}}
@php
    $grossTotal   = floatval($invoice->total_amount);
    $totalDisc    = floatval($invoice->total_discount ?? 0);
    $totalCgst    = round($grandCgst, 2);
    $totalSgst    = round($grandSgst, 2);
    $totalIgst    = round($grandIgst, 2);
    $roundedTotal = round($grossTotal);
    $roundOff     = $roundedTotal - $grossTotal;
    $fmt   = new \NumberFormatter('en_IN', \NumberFormatter::SPELLOUT);
    $words = strtoupper($fmt->format((int)$roundedTotal)) . ' ONLY';
@endphp
<tr>
    <td style="border-bottom:1px solid #000;">
        <table style="width:100%; border-collapse:collapse;">
            <tr>
                <td class="totals-left">
                    <div class="words-head">INVOICE VALUE (RUPEES IN WORDS)</div>
                    <div style="font-size:11.5px; margin-top:3px;">{{ $words }}</div>
                </td>
                <td class="totals-right">
                    <table>
                        <tr><td>GROSS TOTAL</td><td style="text-align:right; font-weight:bold;">{{ number_format($grossTotal,2) }}</td></tr>
                        <tr><td>TOTAL DISCOUNT</td><td style="text-align:right; font-weight:bold;">{{ number_format($totalDisc,2) }}</td></tr>
                        <tr><td>TOTAL CGST</td><td style="text-align:right; font-weight:bold;">{{ number_format($totalCgst,2) }}</td></tr>
                        <tr><td>TOTAL SGST</td><td style="text-align:right; font-weight:bold;">{{ number_format($totalSgst,2) }}</td></tr>
                        <tr><td>TOTAL IGST</td><td style="text-align:right; font-weight:bold;">{{ number_format($totalIgst,2) }}</td></tr>
                        <tr><td>ROUND OFF</td><td style="text-align:right; font-weight:bold;">{{ number_format(abs($roundOff),2) }}</td></tr>
                        <tr><td>FREIGHT/PACKING</td><td style="text-align:right; font-weight:bold;">.00</td></tr>
                        <tr class="inv-total-row">
                            <td style="font-weight:bold; font-size:12px; border-top:2px solid #000;">INVOICE TOTAL</td>
                            <td style="text-align:right; font-weight:bold; font-size:12px; border-top:2px solid #000;">{{ number_format($roundedTotal,2) }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>
    </td>
</tr>

{{-- ── REVERSE CHARGE ── --}}
<tr>
    <td class="rev-charge">AMOUNT OF TAX SUBJECT TO REVERSE CHARGE</td>
</tr>

{{-- ── REMARKS ── --}}
<tr>
    <td class="remarks-row"><span class="bold">Remarks :</span> {{ $invoice->remarks ?? '' }}</td>
</tr>

{{-- ── CERTIFIED + SIGNATURE ── --}}
<tr>
    <td style="border-bottom:1px solid #000;">
        <table style="width:100%; border-collapse:collapse;">
            <tr>
                <td class="footer-left">
                    CERTIFIED THAT ALL THE PARTICULARS GIVEN ABOVE ARE TRUE AND CORRECT
                    &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
                    <span class="bold">ELECTRONIC REFRENCE NUMBER</span><br/>
                    <span class="bold">E WAY BILL NO:</span><br/><br/>
                    &ldquo; Valuation of goods has been done as per Section 15(1) of SGST &amp; CGST Act along with Rule 4 of Value of Supply&rdquo;
                </td>
                <td class="footer-right">
                    {{ $branch->accnt_name }}<br/>
                    <br/>
                    SIGNATURE :<br/>
                    <span class="bold">AUTHORISED SIGNATORY</span><br/>
                    DATE :
                </td>
            </tr>
        </table>
    </td>
</tr>

{{-- ── TAX SUMMARY ── --}}
@php
    $taxGroups = [];
    foreach ($items as $item) {
        $pct     = floatval($item->tax_percent ?? 0);
        $taxable = floatval($item->subtotal);
        $key     = number_format($pct, 2);
        if (!isset($taxGroups[$key])) {
            $taxGroups[$key] = ['pct'=>$pct,'taxable'=>0,'cgst'=>0,'sgst'=>0,'igst'=>0];
        }
        if ($pct > 0) {
            $tAmt = round($taxable * $pct / (100 + $pct), 2);
            $taxGroups[$key]['taxable'] += $taxable;
            $taxGroups[$key]['sgst']    += $isIgst ? 0 : round($tAmt/2, 2);
            $taxGroups[$key]['cgst']    += $isIgst ? 0 : round($tAmt/2, 2);
            $taxGroups[$key]['igst']    += $isIgst ? $tAmt : 0;
        } else {
            $taxGroups[$key]['taxable'] += $taxable;
        }
    }
    $sTaxable = $sCgst = $sSgst = $sIgst = $sTotal = 0;
@endphp
<tr>
    <td>
        <table style="width:100%; border-collapse:collapse;">
            <tr>
                <td style="width:65%; vertical-align:top; border-right:1px solid #000;">
                    <table class="tax-summary" style="width:100%;">
                        <tr class="tax-head-row">
                            <td colspan="6" style="text-align:left; font-weight:bold; font-size:11.5px; padding:2px 4px; border-bottom:1px solid #000;">
                                TAX DESCRIPTION
                            </td>
                        </tr>
                        <tr>
                            <th style="width:14%;">GST TAX %</th>
                            <th style="width:20%;">TAXABLE AMOUNT</th>
                            <th style="width:16%;">CGST TAX</th>
                            <th style="width:16%;">SGST TAX</th>
                            <th style="width:16%;">IGST TAX</th>
                            <th style="width:18%;">TOTAL TAX</th>
                        </tr>
                        @foreach($taxGroups as $key => $grp)
                            @php
                                $rowTotal  = $grp['cgst'] + $grp['sgst'] + $grp['igst'];
                                $sTaxable += $grp['taxable'];
                                $sCgst    += $grp['cgst'];
                                $sSgst    += $grp['sgst'];
                                $sIgst    += $grp['igst'];
                                $sTotal   += $rowTotal;
                            @endphp
                            <tr>
                                <td>{{ $grp['pct'] == 0 ? 'TaxFree' : number_format($grp['pct'],2) }}</td>
                                <td>{{ number_format($grp['taxable'],2) }}</td>
                                <td>{{ number_format($grp['cgst'],2) }}</td>
                                <td>{{ number_format($grp['sgst'],2) }}</td>
                                <td>{{ number_format($grp['igst'],2) }}</td>
                                <td>{{ number_format($rowTotal,2) }}</td>
                            </tr>
                        @endforeach
                        <tr class="grand-row">
                            <td class="bold">GRAND TOTALS</td>
                            <td>{{ number_format($sTaxable,2) }}</td>
                            <td>{{ number_format($sCgst,2) }}</td>
                            <td>{{ number_format($sSgst,2) }}</td>
                            <td>{{ number_format($sIgst,2) }}</td>
                            <td>{{ number_format($sTotal,2) }}</td>
                        </tr>
                    </table>
                </td>
                <td class="tax-sign-td" style="width:35%; vertical-align:top;">
                    <span class="bold">{{ $branch->accnt_name }}</span><br/><br/>
                    SIGNATURE :<br/><br/>
                    <div style="background:#d0d0d0; padding:3px 6px; text-align:center; font-weight:bold;">
                        AUTHORISED SIGNATORY
                    </div><br/>
                    DATE :
                </td>
            </tr>
        </table>
    </td>
</tr>

</table>{{-- outer --}}
</div>{{-- page --}}
</body>
</html>