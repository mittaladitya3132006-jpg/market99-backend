<?php

use App\Http\Controllers\Pcm\ApprovalController;
use App\Http\Controllers\Pcm\AttachmentController;
use App\Http\Controllers\Pcm\AuthController;
use App\Http\Controllers\Pcm\EntryController;
use App\Http\Controllers\Pcm\FinanceController;
use App\Http\Controllers\Pcm\MasterController;
use App\Http\Controllers\Pcm\NotificationController;
use App\Http\Controllers\Pcm\RecoverableController;
use App\Http\Controllers\Pcm\StoreController;
use App\Http\Controllers\Pcm\SyncController;
use App\Http\Controllers\Pcm\TopupController;
use Illuminate\Support\Facades\Route;

// Login/token POS ka Sanctum karta hai. Route par roles.name ka asli naam likha hai.
Route::prefix('api/pcm')->middleware('api')->group(function () {

    Route::middleware('pcm.auth')->group(function () {
        Route::get('auth/me', [AuthController::class, 'me']);

        Route::get('notifications',            [NotificationController::class, 'index']);
        Route::post('notifications/{id}/read', [NotificationController::class, 'markRead']);
        Route::get('attachments/{id}',         [AttachmentController::class, 'download']);
        Route::get('lines/{id}',               [EntryController::class, 'showLine']);

        // Store Manager
        Route::middleware('pcm.role:Store Manager')->group(function () {
            Route::get('store/dashboard',           [StoreController::class, 'dashboard']);
            Route::get('store/expense-types',       [StoreController::class, 'expenseTypes']);
            Route::get('store/limit-hint',          [StoreController::class, 'limitHint']);
            Route::get('entries',                   [EntryController::class, 'index']);
            Route::post('entries',                  [EntryController::class, 'createDraft']);
            Route::get('entries/{hdr}',             [EntryController::class, 'show']);
            Route::put('entries/{hdr}',             [EntryController::class, 'updateDraft']);
            Route::delete('entries/{hdr}',          [EntryController::class, 'deleteDraft']);
            Route::post('entries/{hdr}/validate',   [EntryController::class, 'validateDraft']);
            Route::post('entries/{hdr}/submit',     [EntryController::class, 'submit']);
            Route::post('lines/{id}/attachments',   [AttachmentController::class, 'upload']);
            Route::delete('attachments/{id}',       [AttachmentController::class, 'delete']);
            Route::put('lines/{id}',                [EntryController::class, 'editLine']);
            Route::post('lines/{id}/withdraw',      [EntryController::class, 'withdrawLine']);
            Route::post('lines/{id}/resubmit',      [EntryController::class, 'resubmit']);
            Route::get('recoverables',              [RecoverableController::class, 'index']);
            Route::post('recoverables/{id}/accept', [RecoverableController::class, 'accept']);
            Route::get('topups',                    [TopupController::class, 'index']);
            Route::post('topups',                   [TopupController::class, 'store']);
        });

        // Approvers: role nahi, PCM_APPROVER_MAP decide karta hai (inbox aur approve sirf mapped approver ke liye).
        Route::get('approvals/inbox',         [ApprovalController::class, 'inbox']);
        Route::post('approvals/lines/{id}',   [ApprovalController::class, 'act']);
        Route::post('approvals/bulk-approve', [ApprovalController::class, 'bulkApprove']);

        // Finance, Masters, Sync: Super Admin aur Admin
        Route::middleware('pcm.role:Super Admin,Admin')->group(function () {
            Route::prefix('finance')->group(function () {
                Route::get('topups',                      [FinanceController::class, 'topups']);
                Route::post('topups/{id}',                [FinanceController::class, 'actTopup']);
                Route::get('fusion-monitor',              [FinanceController::class, 'fusionMonitor']);
                Route::post('fusion-monitor/{id}/resend', [FinanceController::class, 'resend']);
                Route::get('month-end',                   [FinanceController::class, 'monthEndPending']);
                Route::post('month-end/lines/{id}',       [FinanceController::class, 'monthEndDecide']);
                Route::post('periods/{period}/close',     [FinanceController::class, 'closePeriod']);
                Route::get('balances',                    [FinanceController::class, 'balances']);
                Route::post('store-closure',              [FinanceController::class, 'storeClosure']);
            });

            Route::get('masters/{master}',      [MasterController::class, 'index']);
            Route::post('masters/{master}',     [MasterController::class, 'store']);
            Route::put('masters/{master}/{id}', [MasterController::class, 'update']);

            Route::get('sync/logs',             [SyncController::class, 'logs']);
            Route::post('sync/run/{interface}', [SyncController::class, 'run']);
        });
    });
});