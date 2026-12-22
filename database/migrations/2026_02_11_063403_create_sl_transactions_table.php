<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sl_head20252026', function (Blueprint $table) {
            $table->id();

            $table->string('invoice_no')->unique();

            $table->string('branch_code', 10)->index();
            $table->string('terminal_code', 10)->index();

            $table->string('financial_year', 4)->index();
            $table->string('fin_year', 20)->index();
            $table->string('fy_code', 10)->nullable()->index();

            $table->string('month_range', 7)->index();
            $table->string('hour_range', 5)->index();

            $table->unsignedBigInteger('customer_id')->nullable()->index();

            $table->decimal('total_qty', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->decimal('total_discount', 12, 2)->default(0);
            $table->decimal('total_tax', 12, 2)->default(0);

            // NEW: POS bill saved time (Frontend)
            $table->dateTime('pos_bill_saved_at')->nullable()->index();

            $table->string('print_status', 20)->default('pending')->index();
            $table->string('tax_region', 20)->nullable()->index();
            $table->string('gst_number', 50)->nullable();
            $table->text('gst_address')->nullable();
            $table->text('ref_invoice_no')->nullable();
            $table->unsignedBigInteger('cn_status')->default(0);
            $table->unsignedInteger('print_count')->default(0);
            $table->timestamp('last_printed_at')->nullable();

            $table->boolean('synced')->default(false)->index();

            // NEW: Two text columns
            $table->unsignedBigInteger('doc_type')->default(1);
            $table->text('mod')->nullable();

            // created_at/updated_at = SERVER timestamps (receive time)
            $table->timestamps();

            $table->index(['branch_code', 'month_range']);
            $table->index(['branch_code', 'month_range', 'hour_range']);
            $table->index(['branch_code', 'terminal_code', 'month_range']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sl_head20252026');
    }
};