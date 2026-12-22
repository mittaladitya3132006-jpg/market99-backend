<?php

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\Api\UserManagementController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\PosStockController;
use App\Http\Controllers\Api\PosSchemeController;
use App\Http\Controllers\POS\CustomerController;
use App\Http\Controllers\Api\PosTransactionController;
use App\Http\Controllers\Api\PosSaleReturnTransactionController;
use App\Http\Controllers\Api\FinYearController;
use App\Http\Controllers\Api\MstEdcController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\PaytmEcrController;
use App\Http\Controllers\Api\PosOtpController;
use App\Http\Controllers\Api\BranchOtpApproverController;
use App\Http\Controllers\Api\OtpPolicyController;
use App\Http\Controllers\Api\OtpActionController;
use App\Http\Controllers\Api\RegOfferSyncController;
use App\Http\Controllers\Api\ItemMasterSyncController;
use App\Http\Controllers\Api\ItemMasterChangesController;
use App\Http\Controllers\Api\ApiConfigController;
use App\Http\Controllers\Api\BranchMasterSyncController;
use App\Http\Controllers\Api\SyncMonitorController;
use App\Http\Controllers\Api\PosInvoiceSeriesController;
use App\Http\Controllers\Api\QzSignController;
use App\Http\Controllers\Api\GstLookupController;
use App\Http\Controllers\Admin\QueueControlController;
use App\Http\Controllers\LicenseController;
use App\Http\Controllers\Api\SaleSummaryController;
use App\Http\Controllers\Api\SaleReturnController;
use App\Http\Controllers\Api\CreditNoteController;
use App\Http\Controllers\Api\StockTrfWHController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\Api\StockWithOffersController;
use App\Http\Controllers\Api\SyncAuditController;
use App\Http\Controllers\Api\DeviceLockSettingController;
use App\Http\Controllers\STOController;
use App\Http\Controllers\SaleOrderBillController;
use App\Http\Controllers\Api\MailReportController;
use App\Http\Controllers\Api\UserSessionController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\InvoicePdfController; 
use App\Http\Controllers\Api\PosTransactionMssqlController;
use App\Http\Controllers\Api\GeminiAssistantController;
use App\Http\Controllers\Api\CashierBranchOtpController;
use App\Http\Controllers\Api\OracleInvoicePushController;
use App\Http\Controllers\DiscountCouponController;
use App\Http\Controllers\Api\BillComparisonController;
use App\Http\Controllers\GiftVoucherController;
use App\Http\Controllers\Api\ItemLookupController;
use App\Http\Controllers\Api\SaleReportController;
use App\Http\Controllers\EInvoiceController;
use App\Http\Controllers\DownloadVersionController;
use App\Http\Controllers\SchemeOfferController;
use App\Http\Controllers\Api\SaleReportXmlController;
use App\Http\Controllers\Api\ErpPosComparisonController;
use App\Http\Controllers\Api\BranchSalesController;
use App\Http\Controllers\Api\PrintServiceStatusController;
use App\Http\Controllers\Api\HourlySummaryController;
use App\Http\Controllers\Api\BranchStockSchemeController;
use App\Http\Controllers\Api\PosSyncHealthController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\StockAuditController;
use App\Http\Controllers\SaleReportSyncController;
use App\Http\Controllers\OracleArSyncController;
use App\Http\Controllers\Api\StoreSalesRankingController;
use App\Http\Controllers\Api\StoreDailySalesTrendController;
use App\Http\Controllers\Api\StoreHourlySalesController;
use App\Http\Controllers\Api\StorePaymentModeController;
use App\Http\Controllers\Api\StoreSubCategorySalesController;
use App\Http\Controllers\Api\StoreTopSellingItemsController;
use App\Http\Controllers\Api\StoreDiscountOfferAnalysisController;
use App\Http\Controllers\Api\StoreSalesPeriodComparisonController;
use App\Http\Controllers\Api\PushCentralSaleSyncToOracleController;
use App\Http\Controllers\Api\SaleReturnLinkDebugController;
use App\Http\Controllers\Api\ExportB2CDataController;
use App\Http\Controllers\StoreReceiptController;
use App\Http\Controllers\StoreShipmentReceiveController;
use App\Http\Controllers\StoreVerificationController;
use App\Http\Controllers\OracleOnhandStockController;
use App\Http\Controllers\StoreShipmentVerificationController;
use App\Http\Controllers\StoreShipmentVerificationReportController;
use App\Http\Controllers\BillModificationController;
use App\Http\Middleware\EnsureShipmentApproved;
use App\Http\Controllers\Api\TerminalBindingController;
use App\Http\Controllers\Api\AppSettingController;
use App\Http\Controllers\StockMovementController;

Route::middleware('auth:sanctum')->prefix('admin/app-settings')->group(function () {
    Route::get('/item-master', [AppSettingController::class, 'showItemMaster']);
    Route::put('/item-master', [AppSettingController::class, 'updateItemMaster'])->middleware('throttle:10,1');
});

Route::middleware('auth:sanctum')->prefix('terminal-binding')->group(function () {
    Route::get('/attempts',       [TerminalBindingController::class, 'attempts']);
    Route::get('/bindings',       [TerminalBindingController::class, 'bindings']);
    Route::post('/approve',       [TerminalBindingController::class, 'approve']);
    Route::post('/status',        [TerminalBindingController::class, 'setStatus']);
    Route::post('/trust-current', [TerminalBindingController::class, 'trustCurrent']);
});
Route::middleware('auth:sanctum')
    ->prefix('pos/bill-modification')
    ->where(['fy' => '[0-9]{8}', 'id' => '[0-9]+'])
    ->group(function () {
        Route::get('search', [BillModificationController::class, 'search']);

        Route::get('{fy}/{id}', [BillModificationController::class, 'show']);
        Route::post('{fy}/{id}/items', [BillModificationController::class, 'editItems']);
        Route::post('{fy}/{id}/customer', [BillModificationController::class, 'editCustomer']);
        Route::post('{fy}/{id}/tender', [BillModificationController::class, 'editTender']);
        Route::post('{fy}/{id}/cancel', [BillModificationController::class, 'cancel']);
    });

Route::prefix('oracle-stock')->group(function () {
        Route::get('orgs', [OracleOnhandStockController::class, 'orgs']);
        Route::get('onhand', [OracleOnhandStockController::class, 'onhand']);
    });

// ── Store Receipt (Transfer Order) ──
Route::middleware(['auth:sanctum'])
    ->prefix('store-receipt')
    ->group(function () {
        // Read-only (live Oracle)
        Route::get('orgs', [StoreReceiptController::class, 'orgs'])->middleware('throttle:60,1');
        Route::get('incoming', [StoreReceiptController::class, 'incoming'])->middleware('throttle:60,1');

        // 1. Shipment lines: Oracle → DB (returns saved rows)
        Route::get('shipments/{shipment}/lines', [StoreShipmentReceiveController::class, 'lines'])->middleware(['throttle:60,1', EnsureShipmentApproved::class]);
        Route::get('shipments/{shipment}/payload', [StoreShipmentReceiveController::class, 'payloadPreview'])->middleware('throttle:60,1');
        // 2. Receive → Inspection → Deliver (receiving page ek ke baad ek call karta hai)
        Route::post('shipments/{shipment}/receive', [StoreShipmentReceiveController::class, 'receive'])->middleware(['throttle:20,1', EnsureShipmentApproved::class]);
        Route::post('shipments/{shipment}/inspect', [StoreShipmentReceiveController::class, 'inspect'])->middleware('throttle:20,1');
        Route::post('shipments/{shipment}/deliver', [StoreShipmentReceiveController::class, 'deliver'])->middleware('throttle:20,1');
        Route::get('shipments/{shipment}/progress', [StoreShipmentReceiveController::class, 'progress'])->middleware('throttle:120,1');
        // 3. Physical verification (scanning) — received shipments only
        Route::get('verification/shipments', [StoreVerificationController::class, 'shipments'])->middleware('throttle:60,1');
        Route::get('verification/{id}', [StoreVerificationController::class, 'show'])->whereNumber('id')->middleware('throttle:120,1');
        Route::post('verification/{id}/box', [StoreVerificationController::class, 'box'])->whereNumber('id')->middleware('throttle:300,1');
        Route::post('verification/{id}/scan', [StoreVerificationController::class, 'scan'])->whereNumber('id')->middleware('throttle:600,1');
        Route::delete('verification/{id}/scans/{scanId}', [StoreVerificationController::class, 'undo'])->whereNumber(['id', 'scanId'])->middleware('throttle:120,1');

        // 4. Scanning page ka Inspection (accept / reject qty ke saath)
        Route::post('verification/{id}/inspect', [StoreVerificationController::class, 'inspect'])->whereNumber('id')->middleware('throttle:10,1');
        Route::prefix('physical')->controller(StoreShipmentVerificationController::class)->group(function () {
            Route::get('current', 'current')->middleware('throttle:60,1');
            Route::get('eligible', 'eligible')->middleware('throttle:60,1');
            Route::post('register', 'register')->middleware('throttle:20,1');

            Route::get('{id}', 'show')->whereNumber('id')->middleware('throttle:120,1');
            Route::get('{id}/item-master', 'itemMaster')->whereNumber('id')->middleware('throttle:120,1');

            Route::post('{id}/scan', 'scan')->whereNumber('id')->middleware('throttle:600,1');
            Route::patch('{id}/scans/{scanId}', 'revise')->whereNumber(['id', 'scanId'])->middleware('throttle:120,1');
            Route::post('{id}/scans/{scanId}/cancel', 'cancelScan')->whereNumber(['id', 'scanId'])->middleware('throttle:120,1');
            Route::post('{id}/boxes', 'completeBox')->whereNumber('id')->middleware('throttle:120,1');

            Route::post('{id}/submit', 'submit')->whereNumber('id')->middleware('throttle:10,1');
            Route::post('{id}/release', 'release')->whereNumber('id')->middleware('throttle:10,1');
            Route::post('{id}/sync', 'sync')->whereNumber('id')->middleware('throttle:120,1');
            // 6. Reports: comparison (shipment wise) + variance (sirf short / excess)
            Route::prefix('report')->controller(StoreShipmentVerificationReportController::class)->group(function () {
                Route::get('/', 'index')->middleware('throttle:60,1');
                Route::get('variance', 'variance')->middleware('throttle:30,1');   // {id} se pehle
                Route::get('{id}', 'show')->whereNumber('id')->middleware('throttle:120,1');
            });
        });
    });
 
Route::get('/debug/export-b2c-data', [ExportB2CDataController::class, 'export']);
Route::get('/debug/sale-return-link-export', [SaleReturnLinkDebugController::class, 'export']);
Route::middleware('auth:sanctum')->group(function () {

    Route::get('/store-sales-ranking', [StoreSalesRankingController::class, 'ranking']);
    Route::get('/store-daily-sales-trend', [StoreDailySalesTrendController::class, 'trend']);
    Route::get('/store-hourly-sales', [StoreHourlySalesController::class, 'hourly']);
    Route::get('/store-payment-mode', [StorePaymentModeController::class, 'paymentMode']);
    Route::get('/store-sub-category-sales', [StoreSubCategorySalesController::class, 'subCategory']);
    Route::get('/store-top-selling-items', [StoreTopSellingItemsController::class, 'topItems']);
    Route::get('/store-discount-offer-analysis', [StoreDiscountOfferAnalysisController::class, 'discountAnalysis']);
    Route::get('/store-sales-period-comparison', [StoreSalesPeriodComparisonController::class, 'compare']);

});

Route::post('/oracle-ar/sync', [OracleArSyncController::class, 'sync']);
Route::post('/sale-report/sync', [SaleReportSyncController::class, 'sync']);

Route::post('/central-sale-sync/push-to-oracle', [PushCentralSaleSyncToOracleController::class, 'pushPendingToOracle']);

Route::middleware('auth:sanctum')->group(function () {

    Route::get('/departments', [DepartmentController::class, 'index']);
    Route::get('/stock-audit/snapshot', [StockAuditController::class, 'snapshot']);
    Route::post('/stock-audit/register', [StockAuditController::class, 'register']);
});
Route::middleware('auth:sanctum')->prefix('print-service-status')->group(function () {
    Route::get('/summary', [PrintServiceStatusController::class, 'summary']);
    Route::get('/detailed', [PrintServiceStatusController::class, 'detailed']);
    Route::get('/offline', [PrintServiceStatusController::class, 'offline']);
});
Route::middleware('auth:sanctum')->prefix('health-status')->group(function () {
    Route::post('/sync-health-heartbeat', [PosSyncHealthController::class, 'heartbeat']);
    Route::get('/sync-health/summary', [PosSyncHealthController::class, 'summary']);
});
Route::middleware('auth:sanctum')->get(
    '/branch-stock-with-scheme',
    [BranchStockSchemeController::class, 'index']
);
// Hourly sales summary push from POS (SQLite WASM) -> Laravel
Route::middleware('auth:sanctum')->post(
    '/sales/hourly-summary',
    [HourlySummaryController::class, 'storeHourlySummary']
);

Route::post('/print-service/heartbeat', [PrintServiceStatusController::class, 'heartbeat']);
Route::middleware(['auth:sanctum'])->group(function () {
    Route::get('/print-service/status', [PrintServiceStatusController::class, 'index']);
});
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/admin/schemes', [SchemeOfferController::class, 'index']);
    Route::get('/admin/schemes/groups', [SchemeOfferController::class, 'groups']);
    Route::get('/admin/schemes/campaign-groups', [SchemeOfferController::class, 'distinctCampaignGroups']);
    Route::post('/admin/schemes', [SchemeOfferController::class, 'store']);
    Route::post('/admin/schemes/groups/{groupName}/items', [SchemeOfferController::class, 'addItemToGroup']);
    Route::patch('/admin/schemes/{id}', [SchemeOfferController::class, 'update']);
    Route::delete('/admin/schemes/{id}', [SchemeOfferController::class, 'destroy']);
});
// Mall management ko jo link jaata hai wo yahi hai. Public rahega, secret (unique_no) + ACTIVE status se chalta hai.
Route::get('/sale-report/xml', [SaleReportXmlController::class, 'export']);

// Links banana / activate-deactivate / mail bhejna: sirf login user (hamari BranchCodeMap screen)
Route::middleware('auth:sanctum')->prefix('sale-report/branch-code-map')->group(function () {
    Route::get('/', [SaleReportXmlController::class, 'branchCodeMapList']);
    Route::post('/upsert', [SaleReportXmlController::class, 'branchCodeMapUpsert']);
    Route::post('/status', [SaleReportXmlController::class, 'branchCodeMapSetStatus']);   // naya: ACTIVE / INACTIVE / PENDING
    Route::post('/send-mail', [SaleReportXmlController::class, 'branchCodeMapSendMail']);
    Route::get('/mail-config', [SaleReportXmlController::class, 'mailConfig']);
});

Route::get('/erp-pos-comparison', [ErpPosComparisonController::class, 'compare']);
Route::get('/print-service/versions', [DownloadVersionController::class, 'printServiceVersions']);
Route::get('/pos-setup/versions', [DownloadVersionController::class, 'posSetupVersions']);


Route::post('/einvoice/generate', [EInvoiceController::class, 'generate']);
Route::get('/einvoice/{id}/status', [EInvoiceController::class, 'status']);
Route::get('/einvoice/{id}/download', [EInvoiceController::class, 'downloadPdf']);

Route::prefix('cashier-otp')->group(function () {
    Route::post('/generate-monthly', [CashierBranchOtpController::class, 'generateMonthlyOtps']);
    
    Route::post('/force-regenerate', [CashierBranchOtpController::class, 'forceRegenerate']);
    
    Route::post('/today-otp', [CashierBranchOtpController::class, 'getTodayOtp']);
    
    Route::post('/verify', [CashierBranchOtpController::class, 'verifyOtp']);
    
    Route::get('/view-otps', [CashierBranchOtpController::class, 'viewOtps']);
    Route::get('/branch-users', [CashierBranchOtpController::class, 'getBranchUsers']);
});
Route::middleware(['auth:sanctum'])->group(function () {
    Route::get('/sale-report/summary', [SaleReportController::class, 'summary']);
    Route::get('/sale-report/{invoice_no}/items', [SaleReportController::class, 'items']);
    Route::get('/cashiers', [UserController::class, 'cashiersByBranch']);
});
Route::post('/discount-coupon/check-range', [DiscountCouponController::class, 'checkRange']);
Route::post('/discount-coupon/validate', [DiscountCouponController::class, 'validate']);
Route::post('/discount-coupon/redeem',   [DiscountCouponController::class, 'redeem']);
Route::get('/discount-coupon/next-number', [DiscountCouponController::class, 'getNextNumber']);
Route::get('/discount-coupon/report/filter-options', [DiscountCouponController::class, 'filterOptions']);
Route::get('/discount-coupon/report', [DiscountCouponController::class, 'report']);
Route::get('/discount-coupon/export', [DiscountCouponController::class, 'exportReport']);
Route::get('/discount-coupon/analytics', [DiscountCouponController::class, 'analytics']);
/*
|--------------------------------------------------------------------------
| PUBLIC
|--------------------------------------------------------------------------
*/
Route::get('/test-oracle', function () {
    putenv('TNS_ADMIN=D:/oracle/wallet/adb_wallet');
    try {
        $result = DB::connection('oracle')->select('select * from XX_AR_INVOICE_STG');
        return response()->json(['status' => 'connected', 'result' => $result]);
    } catch (\Exception $e) {
        return response()->json(['error' => $e->getMessage()]);
    }
});
Route::get('/test', function () {
    return response()->json([
        'status' => true,
        'message' => 'Laravel API Working'
    ]);
});

Route::post('/oracle/push-invoices', [OracleInvoicePushController::class, 'pushInvoices']);
Route::get('/oracle/trigger-push', [OracleInvoicePushController::class, 'triggerPush']);
Route::post('/gemini/ask', [GeminiAssistantController::class, 'ask']);
Route::get('/sale-order-push/invoices', [\App\Http\Controllers\Api\PosTransactionController::class, 'getInvoices']);
Route::prefix('invoices')->group(function () {
 
    // Body: { "invoice_nos": ["S080A27000022", "S080A27000023"] }
    Route::post('/generate-pdf', [InvoicePdfController::class, 'generate']);
 
    Route::get('/generate-all', [InvoicePdfController::class, 'generateAll']);
 
});

Route::post('/login', [AuthController::class, 'login']);      // single login
Route::get('/fin-years', [FinYearController::class, 'index']); // public as you had
Route::post('/public/pos/push-transactions', [PosTransactionController::class, 'pushPublic']);
// for fetch branch in stock tranfer WH - invoice pdf 
Route::get('/branch/{code}', [BranchController::class, 'getByCode']);
Route::get('/invoice/{invoiceNo}', [StockTrfWHController::class, 'getInvoiceByNo']);
Route::get('/health', [HealthController::class, 'index'])->middleware('throttle:30,1');
Route::post('/pos/sync-transaction', [PosTransactionController::class, 'syncTransaction'])
    ->middleware('auth.accesskey');
Route::get('/public/api-config/{code}', [ApiConfigController::class, 'showByCode']);
Route::middleware(['auth:sanctum'])->prefix('admin/sale-sync')->group(function () {

    // Pending sales sync run
    Route::post('/run', [SaleOrderBillController::class, 'processPendingSales']);

    // Single invoice sync
    Route::post('/single/{invoiceNo}', [SaleOrderBillController::class, 'processSingleSale']);

    // Failed sync retry
    Route::post('/retry-failed', [SaleOrderBillController::class, 'retryFailedSales']);

    // Sync status list
    Route::get('/status', [SaleOrderBillController::class, 'syncStatus']);

});

Route::prefix('licenses')->group(function () {
    Route::post('/validate', [LicenseController::class, 'validate']);
    Route::post('/generate', [LicenseController::class, 'generate']);
    Route::post('/renew', [LicenseController::class, 'renew']);
    Route::post('/history', [LicenseController::class, 'getHistory']);
    Route::post('/details', [LicenseController::class, 'getLicenseDetails']);
    Route::post('/deactivate', [LicenseController::class, 'deactivate']);
    Route::post('/reactivate', [LicenseController::class, 'reactivate']);
    Route::get('/all', [LicenseController::class, 'getAllLicenses']);
    Route::post('/check-device', [LicenseController::class, 'checkDeviceId']); // New route
    Route::post('/reactivate-by-device', [LicenseController::class, 'reactivateByDeviceId']); // New route
});

// Gift Voucher routes
Route::middleware('auth:sanctum')->prefix('gift-vouchers')->group(function () {
    Route::get('/',                        [GiftVoucherController::class, 'index']);
    Route::post('/',                       [GiftVoucherController::class, 'store']);
    Route::get('/{voucher_no}/validate',   [GiftVoucherController::class, 'validateVoucher']);
    Route::post('/{voucher_no}/redeem',    [GiftVoucherController::class, 'redeem']);
    Route::post('/{voucher_no}/cancel',    [GiftVoucherController::class, 'cancel']);
});


/*
|--------------------------------------------------------------------------
| AUTHENTICATED (COMMON)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum'])->prefix('admin/queue')->group(function () {

    Route::post('/start-pos', [QueueControlController::class, 'startPosQueue']);
    Route::post('/start-stock', [QueueControlController::class, 'startStockQueue']);
    Route::post('/run-once-pos', [QueueControlController::class, 'runOncePos']);
    Route::post('/stop', [QueueControlController::class, 'stopAll']);

});
    Route::prefix('pos/sto')->group(function () {
    Route::post('/sto-numbers',         [STOController::class, 'getStoNumbers']);
    Route::post('/registered-stos',     [STOController::class, 'getRegisteredStos']);
    Route::post('/confirm',             [STOController::class, 'confirmSto']);
    Route::post('/list',                [STOController::class, 'listSto']);
    Route::post('/scan-insert',         [STOController::class, 'scanInsert']);
    Route::post('/scanned-items',       [STOController::class, 'getScannedItems']);
    Route::post('/cancel-item',         [STOController::class, 'cancelItem']);
    Route::post('/update-phy-qty',      [STOController::class, 'updatePhyQty']);
    Route::post('/stats',               [STOController::class, 'getStoStats']);
    Route::post('/insert-duplicate-item', [STOController::class, 'insertDuplicateItem']);
    Route::post('/fetch-item-for-scan', [STOController::class, 'fetchItemForScan']);
    Route::post('/item-history', [STOController::class, 'getItemHistory']);
    Route::post('/doc-summary', [STOController::class, 'getDocSummary']);
    Route::post('/insert-zero-items', [STOController::class, 'insertZeroItems']);
    Route::post('/submit-sto', [STOController::class, 'submitSto']);
    Route::post('/validate-doc-access', [STOController::class, 'validateDocAccess']);
    Route::post('/submitted-stos', [STOController::class, 'getSubmittedStos']);
    Route::post('/scanned-report', [STOController::class, 'getScannedReport']);
    Route::post('/variance-cancelled-report', [STOController::class, 'getVarianceCancelledReport']);
    Route::post('/submit-box', [STOController::class, 'submitBox']);
    Route::post('/submitted-boxes', [STOController::class, 'getSubmittedBoxes']);
    Route::post('/unsubmit-box', [STOController::class, 'unsubmitBox']);

});
Route::middleware('auth:sanctum')->prefix('admin/device-lock')->group(function () {
    Route::get('global',       [DeviceLockSettingController::class, 'global']);
    Route::put('global',       [DeviceLockSettingController::class, 'updateGlobal']);
    Route::get('roles',        [DeviceLockSettingController::class, 'roles']);
    Route::post('role',        [DeviceLockSettingController::class, 'upsertRole']);
    Route::get('users',        [DeviceLockSettingController::class, 'users']);
    Route::post('user',        [DeviceLockSettingController::class, 'upsertUser']);
    Route::delete('{type}/{id}', [DeviceLockSettingController::class, 'destroy']);
    Route::get('all-users',    [DeviceLockSettingController::class, 'allUsers']);
    Route::get('all-roles',    [DeviceLockSettingController::class, 'allRoles']);
});

Route::middleware('auth:sanctum')->group(function () {

    Route::get('branch-sales/summary', [BranchSalesController::class, 'summary']);
    Route::get('branch-sales/hourly', [BranchSalesController::class, 'hourly']);
    
    Route::get('/items/barcode/{code}', [ItemLookupController::class, 'lookupByBarcode']);

    Route::get('/pos/failed-sync-list', [PosTransactionController::class, 'failedSyncList']);
    Route::post('/pos/failed-sync-update/{id}', [PosTransactionController::class, 'updateFailedSync']);
    Route::delete('/pos/failed-sync-delete/{id}', [PosTransactionController::class, 'deleteFailedSync']);
    Route::post('/pos/failed-sync-resync/{id}', [PosTransactionController::class, 'resyncFailedSync']);

    

    // Bill comparison endpoints
    
    Route::prefix('pos/bill-comparison')->group(function () {

        // POS server — serves its own raw bills for a date range
        Route::get('/', [BillComparisonController::class, 'index']);

        // Central server — compares POS vs Central bills
        Route::get('/compare', [BillComparisonController::class, 'compare']);

        // Central server — branch + date wise 3-way count summary (POS/Central/ERP)
        Route::get('/store-date-summary', [BillComparisonController::class, 'storeDateSummary']);

        // Central server — drill-down: all invoices for one branch + date
        Route::get('/branch-invoices', [BillComparisonController::class, 'branchInvoices']);

        Route::get('/invoice-items/{invoiceNo}', [BillComparisonController::class, 'invoiceItems']);

        // Central server — ERP payload preview (exact same payload ProcessSaleBill would send)
        Route::get('/payload/{invoiceNo}', [BillComparisonController::class, 'payload']);

        // Central server — push a (possibly edited) payload directly to ERP, sync
        Route::post('/push-to-erp/{invoiceNo}', [BillComparisonController::class, 'pushToErp']);

        // Central server — resync a single invoice, POS -> Central
        Route::post('/resync/{invoiceNo}', [BillComparisonController::class, 'resync']);

        // Central server — bulk resync, POS -> Central (old name, kept for compatibility)
        Route::post('/resync-bulk', [BillComparisonController::class, 'resyncBulk']);

        // Central server — bulk sync, POS -> Central (new name used by the dashboard)
        Route::post('/sync-to-central', [BillComparisonController::class, 'syncToCentral']);

        // Central server — bulk sync, Central -> ERP/Oracle ADB
        Route::post('/sync-to-erp', [BillComparisonController::class, 'syncToErp']);
    });
    Route::get('/pos/bill-comparison/max-invoice-no', [BillComparisonController::class, 'maxInvoiceNo']);
    Route::get('/pos/bill-comparison/reconcile-invoice-series', [BillComparisonController::class, 'reconcileInvoiceSeries']);
        // POS: EDC
    Route::get('/pos/edc', [MstEdcController::class, 'index']);
    Route::post('/pos/edc', [MstEdcController::class, 'store']);
    Route::put('/pos/edc/{id}', [MstEdcController::class, 'update']);
    Route::delete('/pos/edc/{id}', [MstEdcController::class, 'destroy']);
    Route::post('/pos/edc/{id}/activate', [MstEdcController::class, 'activate']);
    Route::get('/pos/edc/active', [MstEdcController::class, 'active']);

    // GLOBAL heartbeat for device locking (ALL users)
    Route::get('/auth/ping', [AuthController::class, 'ping']);
    Route::post('/auth/refresh-token', [AuthController::class, 'refreshToken']);
    Route::get('/pos/otp-policy', [PosOtpController::class, 'policy']);
    Route::post('/pos/totp/setup', [PosOtpController::class, 'setup']);
    Route::post('/pos/totp/confirm', [PosOtpController::class, 'confirm']);
    Route::post('/pos/totp/verify', [PosOtpController::class, 'verify']);
    
    Route::get('/paytm-ecr/brute', [PaytmEcrController::class, 'bruteForceChecksum']);
    Route::get('/paytm-ecr/test-checksum', [PaytmEcrController::class, 'testChecksumFixed']);

    Route::get('/otp/branch-approvers', [BranchOtpApproverController::class, 'index']);
    Route::get('/otp/branch-approvers/{branchCode}', [BranchOtpApproverController::class, 'show']);
    Route::post('/otp/branch-approvers/{branchCode}/add', [BranchOtpApproverController::class, 'add']);
    Route::post('/otp/branch-approvers/{id}/status', [BranchOtpApproverController::class, 'updateStatus']);
    Route::delete('/otp/branch-approvers/{id}', [BranchOtpApproverController::class, 'destroy']);

    Route::get('/otp/policies/meta', [OtpPolicyController::class, 'meta']);

    Route::get('/otp/policies/global', [OtpPolicyController::class, 'global']);
    Route::post('/otp/policies/global', [OtpPolicyController::class, 'saveGlobal']);

    Route::get('/otp/policies/branch/{branchId}', [OtpPolicyController::class, 'branch']);
    Route::post('/otp/policies/branch/{branchId}', [OtpPolicyController::class, 'saveBranch']);

    Route::get('/otp/actions', [OtpActionController::class, 'index']);
    Route::post('/otp/actions', [OtpActionController::class, 'store']);
    Route::put('/otp/actions/{id}', [OtpActionController::class, 'update']);
    Route::delete('/otp/actions/{id}', [OtpActionController::class, 'destroy']);
    Route::get('/otp/actions/match', [OtpActionController::class, 'match']);
    
    // ─── USER MANAGEMENT ROUTES ──────────────────────────────────────────────
    Route::prefix('users')->group(function () {
        // Create user
        Route::post('/create', [UserManagementController::class, 'store']);
        
        // List all users
        Route::get('/list', [UserManagementController::class, 'listUsers']);
        
        // Get single user
        Route::get('/{id}', [UserManagementController::class, 'showUser']);
        
        // Update user
        Route::put('/update/{id}', [UserManagementController::class, 'updateUser']);
        
        // Delete user
        Route::delete('/delete/{id}', [UserManagementController::class, 'deleteUser']);
        
        // Toggle user status
        Route::patch('/toggle-status/{id}', [UserManagementController::class, 'toggleUserStatus']);
    });

    // ─── USER BRANCH MAPPING ROUTES ──────────────────────────────────────────
    Route::prefix('user-branch-mapping')->group(function () {
        // Get dropdown data
        Route::get('/dropdowns', [UserManagementController::class, 'mappingDropdowns']);
        
        // Get mapping list
        Route::get('/list', [UserManagementController::class, 'mappingList']);
        
        // Store mapping
        Route::post('/store', [UserManagementController::class, 'mapUserToBranch']);
        
        // Deactivate mapping
        Route::post('/deactivate/{id}', [UserManagementController::class, 'deactivateMapping']);
    });

    // Roles / Permissions
    Route::get('/roles', [RoleController::class, 'index']);
    Route::post('/roles', [RoleController::class, 'store']);                          // ← NEW
    Route::put('/roles/{roleId}', [RoleController::class, 'update']);                 // ← NEW
    Route::patch('/roles/{roleId}/toggle-status', [RoleController::class, 'toggleStatus']); // ← NEW

    Route::get('/roles/{roleId}/menu-permissions', [RoleController::class, 'menuPermissions']);
    Route::post('/roles/{roleId}/menu-permissions', [RoleController::class, 'saveMenuPermissions']);
    Route::post('/roles/{roleId}/default-dashboard', [RoleController::class, 'saveDefaultDashboard']);   // ← NEW

    // Users / Permissions
    Route::get('/users', [UserController::class, 'index']);
    Route::get('/users/{userId}/menu-permissions', [UserController::class, 'menuPermissions']);
    Route::post('/users/{userId}/menu-permissions', [UserController::class, 'saveMenuPermissions']);
    Route::post('/users/copy-menu-permissions', [UserController::class, 'copyMenuPermissions']);
    Route::post('/users/{userId}/default-dashboard', [UserController::class, 'saveDefaultDashboard']);   // ← NEW

    Route::get('/user-sessions', [UserSessionController::class, 'index']);
    Route::put('/user-sessions/terminate/{id}', [UserSessionController::class, 'terminate']);
    // Branches / Master Sync
    Route::get('/branches', [BranchController::class, 'index']);

    Route::get('/sync/item-master', [SyncController::class, 'itemMaster']);
    Route::get('/sync/item-master/changes', [ItemMasterChangesController::class, 'index'])->middleware('throttle:120,1');

    // Scheme Master Sync
    Route::post('/masters/sync/reg-offer', [RegOfferSyncController::class, 'sync']);

    // Item Master Sync
    Route::post('/masters/sync/item-master', [ItemMasterSyncController::class, 'sync']);

    // Branch Master Sync
    Route::post('/masters/sync/branch-master', [BranchMasterSyncController::class, 'sync']);
    
    // Stock Master Sync
    Route::post('/masters/sync/stock', [PosStockController::class, 'syncAllBranches']);
    Route::post('/pos/stock-sync/run', [PosStockController::class, 'run']);
    Route::post('/pos-stock/force-sync', [PosStockController::class, 'forceSync']);
    Route::get('/sync/status', [SyncMonitorController::class, 'status']);

    Route::get('/sync/history', [SyncMonitorController::class, 'history']);
    
    Route::get('/pos/last-stock-sync', [PosStockController::class, 'lastSync']);
    Route::get('/pos/stock-sync/last', [PosStockController::class, 'lastSync']);
    // Menus
    Route::get('/menus', [MenuController::class, 'index']);
    Route::get('/menus/clear-cache', [MenuController::class, 'clearCache']);
    Route::get('/menus/all', [MenuController::class, 'allMenus']);
    Route::post('/menus', [MenuController::class, 'store']);
    Route::put('/menus/{id}', [MenuController::class, 'update']);
    Route::delete('/menus/{id}', [MenuController::class, 'destroy']);

    // Paytm ECR
    Route::post('/paytm-ecr/request', [PaytmEcrController::class, 'requestPayment']);
    Route::post('/paytm-ecr/status',  [PaytmEcrController::class, 'checkStatus']);
    Route::post('/ecr/payment/request/debug', [PaytmEcrController::class, 'debugAllVariants']);
    Route::post('/ecr/void', [PaytmEcrController::class, 'voidTransaction']);

    // API Config
    Route::get('/api-configs', [ApiConfigController::class, 'index']);
    Route::post('/api-configs', [ApiConfigController::class, 'store']);
    Route::get('/api-configs/{id}', [ApiConfigController::class, 'show']);
    Route::put('/api-configs/{id}', [ApiConfigController::class, 'update']);
    Route::delete('/api-configs/{id}', [ApiConfigController::class, 'destroy']);

    // Financial Year close books
    Route::post('/fin-years/close-books', [FinYearController::class, 'closeBooks']);
    Route::get('/fin-years/check-closing', [FinYearController::class, 'checkClosingEligibility']);

    // Logout (common)
    Route::post('/auth/clear-cache', [AuthController::class, 'clearCache']);

    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/pos/gst-lookup', [GstLookupController::class, 'lookup']);
    Route::get('/sale-summary', [SaleSummaryController::class, 'summary']);

    Route::post('/sync-audit',  [SyncAuditController::class, 'store']);
    Route::get('/sync-audit',   [SyncAuditController::class, 'index']);
    
    Route::prefix('stock-with-offers')->group(function () {
        Route::get('/', [StockWithOffersController::class, 'index']);
        Route::get('/export', [StockWithOffersController::class, 'export']);

    });

    // Save Discount Coupon
    Route::post('/discount-coupon/save', [DiscountCouponController::class, 'store']);
    // ── Shifts (Day Start / Day End) ──────────────────
    Route::get('/shifts/current',          [ShiftController::class, 'current']);
    Route::get('/shifts/report',           [ShiftController::class, 'report']);
    Route::get('/shifts/branches',         [ShiftController::class, 'branchesDropdown']);
    Route::get('/shifts',                  [ShiftController::class, 'index']);
    Route::post('/shifts/open',            [ShiftController::class, 'open']);
    Route::get('/shifts/{shift}',          [ShiftController::class, 'show']);
    Route::post('/shifts/{shift}/close',   [ShiftController::class, 'close']);
    Route::apiResource(
        'mail-reports',
        MailReportController::class
    );
    
});

/*
|--------------------------------------------------------------------------
| POS ROUTES (must have pos.session)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'pos.session'])->group(function () {

    // optional ping for POS only (keep if you want, but provider should use /auth/ping)
    Route::get('/pos/ping', fn() => response()->json(['ok' => true]));
    Route::get('/pos/my-terminal', function () {
        $terminal = \Illuminate\Support\Facades\DB::table('pos_terminals')
            ->where('user_id', auth()->id())
            ->where('active', 1)
            ->first();

        return response()->json(['terminal' => $terminal]);
    });
    // POS: stock/scheme sync
    Route::get('/pos/stock-sync', [PosStockController::class, 'sync']);
    Route::get('/pos/scheme-sync', [PosSchemeController::class, 'sync']);
    Route::post('/pos/manual-stock-sync', [PosStockController::class, 'manualSync']);
    Route::get('/pos/stock-sync/delta', [PosStockController::class, 'delta']);

    // POS: customers
    Route::get('/pos/sync-customers', [\App\Http\Controllers\POS\CustomerSyncController::class, 'index']);
    Route::post('/pos/customers', [\App\Http\Controllers\POS\CustomerController::class, 'store']);
    Route::get('/customers/search', [\App\Http\Controllers\POS\CustomerController::class, 'search']);
    Route::get('/customers/{id}', [CustomerController::class, 'show']);
    Route::put('/pos/customers/{id}', [CustomerController::class, 'update']);

    // POS: transactions + bootstrap
    Route::post('/pos/push-transactions', [PosTransactionController::class, 'push']);
    Route::post('/pos/central/push-transactions',[PosTransactionMssqlController::class, 'push']);
    Route::post('/pos/push-failed-sync', [PosTransactionController::class, 'pushFailedSync']);
    Route::get('/pos/bootstrap', [BranchController::class, 'bootstrap']);



    // Invoice series
    Route::post('/pos/invoice-series/update', [PosInvoiceSeriesController::class, 'update']);
    Route::get('/pos/invoice-series', [PosInvoiceSeriesController::class, 'index']);
    Route::post('/pos/invoice-series/generate', [PosInvoiceSeriesController::class, 'generate']);
    Route::post('/pos/qz-sign', [QzSignController::class, 'sign']);

    Route::get('/pos/sale-return/history', [\App\Http\Controllers\Api\SaleReturnController::class, 'getItemHistory']);
    Route::post('/pos/sale-return/push', [\App\Http\Controllers\Api\PosSaleReturnTransactionController::class, 'push']);
    Route::get('/pos/sale-return/search', [\App\Http\Controllers\Api\SaleReturnController::class, 'searchItems']);
    Route::get('/pos/sale-return/branch-invoices', [SaleReturnController::class, 'getBranchInvoiceSummary']);
    Route::get('sale-return/invoice-list',   [SaleReturnController::class, 'getInvoiceList']);
    Route::get('sale-return/invoice-detail', [SaleReturnController::class, 'getInvoiceDetail']);
    // Credit Notes
    Route::get('/credit-notes', [CreditNoteController::class, 'search']);
    Route::get('/credit-notes/{invoice_no}', [CreditNoteController::class, 'items']);
    
        // Stock Transfer to WH — save transaction
    Route::post('/pos/stock-trf-wh/push', [StockTrfWHController::class, 'push']);
    Route::get('/pos/branch/find', [StockTrfWHController::class, 'findBranch']);
    Route::get('/pos/branch/search', [StockTrfWHController::class, 'searchBranch']);
    Route::get('/invoice-series', [StockTrfWHController::class, 'getInvoiceSeries']);

    
});

/*
|--------------------------------------------------------------------------
| CORS PREFLIGHT (optional)
|--------------------------------------------------------------------------
*/
Route::options('{any}', function () {
    return response()->json([], 200);
})->where('any', '.*');

// Stock Movement (subinventory / locator transfer)
Route::middleware(['auth:sanctum'])
    ->prefix('stock-movements')
    ->controller(StockMovementController::class)
    ->group(function () {
        Route::get('orgs', 'orgs')->middleware('throttle:60,1');
        Route::post('stock/lookup', 'lookup')->middleware('throttle:30,1');
        Route::get('stock', 'stock')->middleware('throttle:60,1');
        Route::get('locations', 'locations')->middleware('throttle:60,1');

        Route::get('/', 'index')->middleware('throttle:60,1');
        Route::post('/', 'store')->middleware('throttle:20,1');

        Route::get('{id}', 'show')->whereNumber('id')->middleware('throttle:60,1');
        Route::post('{id}/retry', 'retry')->whereNumber('id')->middleware('throttle:20,1');
        Route::post('{id}/cancel', 'cancel')->whereNumber('id')->middleware('throttle:20,1');
    });
