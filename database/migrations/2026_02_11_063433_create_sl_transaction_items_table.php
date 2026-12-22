<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sl_transaction20252026', function (Blueprint $table) {
            $table->id();

            $table->string('invoice_no')->index('sti2526_inv_idx');

            $table->string('branch_code', 10)->index('sti2526_br_idx');
            $table->string('terminal_code', 10)->index('sti2526_ctr_idx');

            $table->unsignedBigInteger('customer_id')->nullable()->index(); // matches your live DB

            $table->string('financial_year', 4)->index('sti2526_fy_idx');
            // $table->string('fin_year', 20)->index('sti2526_finy_idx');
            // $table->string('fy_code', 10)->nullable()->index('sti2526_fyc_idx');

            // $table->string('month_range', 7)->index('sti2526_mr_idx');
            // $table->string('hour_range', 5)->index('sti2526_hr_idx');

            $table->string('item_code')->index('sti2526_item_idx');
            $table->string('item_name')->nullable();
            $table->string('print_desc')->nullable();
            $table->text('ref_invoice_no')->nullable();
            $table->unsignedBigInteger('cn_status')->default(0);
            $table->string('scheme_code')->nullable();

            $table->decimal('qty', 12, 2);
            $table->decimal('rate', 12, 2);
            $table->decimal('tax_percent', 6, 2)->default(0);

            $table->decimal('discount', 12, 2)->default(0);
            $table->decimal('subtotal', 12, 2);

            // Existing (keep for backward compatibility)
            $table->timestamp('pos_created_at')->nullable();

            // NEW 1: POS scan time (Frontend per item)
            $table->dateTime('pos_scanned_at')->nullable()->index();

            // NEW 2: POS bill saved time (Frontend invoice save time copied on each item)
            $table->dateTime('pos_bill_saved_at')->nullable()->index();

            // created_at/updated_at = SERVER timestamps
            $table->timestamps();

            $table->index(['branch_code'], 'sti2526_br_mr_idx');
            $table->index(['branch_code', 'item_code'], 'sti2526_br_mr_it_idx');
            $table->index(['invoice_no', 'item_code'], 'sti2526_inv_it_idx');

            // useful analytics indexes
            $table->index(['invoice_no', 'pos_scanned_at'], 'sti2526_inv_scan_idx');
            $table->index(['branch_code', 'pos_bill_saved_at'], 'sti2526_br_billsave_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sl_transaction20252026');
    }
};