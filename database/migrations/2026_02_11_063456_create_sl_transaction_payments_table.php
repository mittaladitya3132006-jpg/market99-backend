<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sl_mpm20252026', function (Blueprint $table) {
            $table->id();

            $table->string('invoice_no')->index('mpm2526_inv_idx');

            $table->unsignedBigInteger('customer_id')->nullable()->index(); // matches your live DB

            $table->string('branch_code', 10)->index('mpm2526_br_idx');
            $table->string('terminal_code', 10)->index('mpm2526_ctr_idx');

            $table->string('financial_year', 4)->index('mpm2526_fy_idx');
            // $table->string('fin_year', 20)->index('mpm2526_finy_idx');
            // $table->string('fy_code', 10)->nullable()->index('mpm2526_fyc_idx');

            // $table->string('month_range', 7)->index('mpm2526_mr_idx');
            // $table->string('hour_range', 5)->index('mpm2526_hr_idx');

            $table->string('mode', 20)->index('mpm2526_mode_idx');
            $table->decimal('amount', 12, 2)->default(0);
            $table->decimal('cn_adj_amount', 12, 2)->default(0);
            $table->string('edc_terminal_id')->nullable();
            $table->string('edc_tid')->nullable();
            $table->string('edc_mid')->nullable();
            $table->string('upi_vpa')->nullable();

            $table->string('paytm_merchant_txn_id')->nullable()->index('mpm2526_paytm_txn_idx');
            $table->string('paytm_order_id')->nullable();
            $table->string('paytm_rrn')->nullable();
            $table->string('paytm_response_code')->nullable();
            $table->string('paytm_response_msg')->nullable();

            $table->string('rrn')->nullable();
            $table->string('auth_code')->nullable();
            $table->string('card_last4', 10)->nullable();

            $table->string('status', 20)->default('success')->index('mpm2526_status_idx');
            $table->boolean('synced')->default(false)->index('mpm2526_synced_idx');
            $table->text('ref_invoice_no')->nullable();
            $table->unsignedBigInteger('cn_adj_status')->default(0);
            // Existing (keep)
            $table->timestamp('pos_created_at')->nullable();

            // NEW: POS bill saved time (Frontend)
            $table->dateTime('pos_bill_saved_at')->nullable()->index();

            // server timestamps
            $table->timestamps();

            $table->index(['branch_code'], 'mpm2526_br_mr_idx');
            $table->index(['branch_code','mode'], 'mpm2526_br_mr_mode_idx');
            $table->index(['invoice_no', 'mode'], 'mpm2526_inv_mode_idx');

            // analytics
            $table->index(['invoice_no', 'pos_bill_saved_at'], 'mpm2526_inv_billsave_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sl_mpm20252026');
    }
};