<?php

return [
    // store_receipts / store_receipt_lines / store_receipt_line_lots / store_receipt_scans — MSSQL connection
    'receipt_connection' => env('WMS_RECEIPT_DB_CONNECTION', 'sqlsrv'),

    // Store org dropdown source
    //   oracle (default): api_configs 'inventory_organizations_lookup' (B2C sync wala) — 6 ghante cache
    //   fail / 'list' → table ya comma list
    'store_orgs' => [
        'source'      => env('WMS_ORG_SOURCE', 'oracle'),
        'api_code'    => env('WMS_ORG_API_CODE', 'inventory_organizations_lookup'),
        'exclude'     => env('WMS_ORG_EXCLUDE', 'M99_IMO'),       // master org dropdown me nahi (comma list; warehouses bhi daal sakte ho)
        'connection'  => env('WMS_ORG_DB_CONNECTION'),
        'table'       => env('WMS_ORG_TABLE'),
        'code_column' => env('WMS_ORG_CODE_COLUMN', 'organization_code'),
        'name_column' => env('WMS_ORG_NAME_COLUMN'),
        'list'        => env('WMS_STORE_ORGS', ''),
    ],

    // Box number fallback (Oracle lineDFF.boxNumber na ho tab)
    'connection'        => env('WMS_DB_CONNECTION'),
    'box_table'         => 'shipment_line_boxes',
    'box_line_column'   => 'shipment_line_id',
    'box_number_column' => 'box_number',

    // Store user ki branch ka Oracle org code user object me kahan hai (data_get path).
    // Value mili → store mode (branch fixed). null → admin mode (saari branches).
    'user_org_path' => env('WMS_USER_ORG_PATH', 'branch.oracle_org_code'),

    // UI date range ki max length
    'incoming_max_range_days' => env('WMS_INCOMING_MAX_RANGE_DAYS', 366),

    // Incoming list ki DueDate window (from/to na aaye tab default) (Oracle ko org ke saath ek date/number filter chahiye)
    'incoming_lookback_days'  => env('WMS_INCOMING_LOOKBACK_DAYS', 180),
    'incoming_lookahead_days' => env('WMS_INCOMING_LOOKAHEAD_DAYS', 90),

    // ── Scanning ──
    // false = Check In receives the full document qty (physical scan form will be separate)
    // true  = Check In receives only the scanned qty
    'scan_before_check_in' => env('WMS_SCAN_BEFORE_CHECK_IN', false),
    // true = RECEIVE se pehle har line ka box scan zaroori
    'require_box_scan'    => env('WMS_REQUIRE_BOX_SCAN', false),
    // true = BOX scan + full=true se poora box ek baar me count (item-by-item nahi)
    'allow_full_box_scan' => env('WMS_ALLOW_FULL_BOX_SCAN', false),

    // Barcode → item number lookup (null table = scanned code hi item number maana jaayega)
    'item_barcode' => [
        'connection'     => env('WMS_BARCODE_DB_CONNECTION'),
        'table'          => env('WMS_BARCODE_TABLE'),            // e.g. item_barcodes
        'barcode_column' => env('WMS_BARCODE_COLUMN', 'barcode'),
        'item_column'    => env('WMS_BARCODE_ITEM_COLUMN', 'item_code'),
    ],

    // ── Oracle steps ──
    // false (current) = Start Receiving runs RECEIVE only; Inspection + Deliver come after physical verification
    // true            = RECEIVE → INSPECT → DELIVER run back to back
    'auto_chain' => env('WMS_AUTO_CHAIN', false),

    // ── Inspection / Deliver ──
    'reject_reason_required' => env('WMS_REJECT_REASON_REQUIRED', true),

    // Store subinventory / locator (B2C stock reduction wale) — RECEIVE aur DELIVER dono me jaate hain
    'default_subinventory'   => env('WMS_DEFAULT_SUBINVENTORY', 'Main-Salea'),
    'default_locator'        => env('WMS_DEFAULT_LOCATOR', 'MAIN'),
    'ess_settle_seconds' => env('WMS_ESS_SETTLE_SECONDS', 60),
    'receive_insert_and_process' => env('WMS_RECEIVE_INSERT_AND_PROCESS', false),

    'queue_connection' => env('WMS_QUEUE_CONNECTION', 'database_long'),
    'queue'            => env('WMS_QUEUE', 'store_receipt'),


    'item_master' => [
        'connection' => env('WMS_ITEM_MASTER_CONNECTION', 'sqlsrv'),
        'table'      => env('WMS_ITEM_MASTER_TABLE', 'm99itemmaster'),
        'columns'    => [
            'code' => 'itemCode',
            'desc' => 'itemDesc',
            'name' => 'itemName',
            'rate' => 'saleRate',
            'dept' => 'department',
            'cat'  => 'category',
            'sub'  => 'subCategory',
        ],
    ],

    // true = box number shipment ke boxes me se hi hona chahiye (shipment me box numbers hon tabhi check)
    'verify_box_in_shipment' => env('WMS_VERIFY_BOX_IN_SHIPMENT', true),
        // user_sessions (login sessions, terminal_fingerprint) kis connection par hai — null = default
    'session_connection' => env('WMS_SESSION_DB_CONNECTION'),
];