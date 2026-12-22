<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_trf_wh_head', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_no', 50);
            $table->string('from_branch_code', 20);
            $table->string('to_branch_code', 20);
            $table->string('to_branch_name', 150)->nullable();
            $table->string('terminal_code', 20)->nullable();
            $table->bigInteger('user_id')->nullable();
            $table->string('financial_year', 20)->nullable();
            $table->string('fin_year', 20)->nullable();
            $table->string('fy_code', 10)->nullable();
            $table->string('month_range', 20)->nullable();
            $table->string('hour_range', 20)->nullable();
            $table->integer('doc_type')->default(5);
            $table->decimal('total_qty', 10, 2)->default(0.00);
            $table->decimal('total_amount', 12, 2)->default(0.00);
            $table->decimal('total_tax', 12, 2)->default(0.00);
            $table->string('status', 20)->default('pending');
            $table->string('mod', 20)->default('Online');
            $table->dateTime('pos_bill_saved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_trf_wh_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('head_id')->constrained('stock_trf_wh_head')->cascadeOnDelete();
            $table->string('invoice_no', 50);
            $table->string('item_code', 50);
            $table->string('item_name', 150);
            $table->string('print_desc', 255)->nullable();
            $table->decimal('qty', 10, 2);
            $table->decimal('rate', 10, 2)->default(0.00);
            $table->decimal('tax_percent', 5, 2)->default(0.00);
            $table->decimal('discount', 10, 2)->default(0.00);
            $table->decimal('subtotal', 12, 2);
            $table->dateTime('scanned_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_trf_wh_items'); // items pehle drop hoga (FK dependency)
        Schema::dropIfExists('stock_trf_wh_head');
    }
};