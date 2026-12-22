<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up()
    {
        Schema::create('m99_inventory', function (Blueprint $table) {
            $table->id();
            $table->string('doc_no', 255);
            $table->string('boxNo', 50)->nullable();
            $table->string('itemCode', 100)->nullable();

            $table->decimal('saleRate', 10, 2)->nullable();

            $table->integer('phyQty')->default(0);
            $table->integer('sysQty')->default(0);
            $table->integer('diff')->default(0);

            $table->dateTime('date')->nullable();

            $table->string('i_branchName', 255)->nullable();
            $table->string('i_BranchCode', 50)->nullable();

            $table->string('i_StoNo', 100)->nullable();
            $table->string('i_StoDate', 255)->nullable();

            $table->string('i_department', 100)->nullable();
            $table->string('i_category', 100)->nullable();
            $table->string('i_subCategory', 100)->nullable();

            $table->text('i_description')->nullable();
            $table->string('i_itemname', 255)->nullable();

            // 🔴 FIX: datatype correct
            $table->unsignedBigInteger('userId')->nullable();

            $table->string('userGroup', 50)->nullable();
            $table->string('itemStatus', 50)->default('scanned');
            $table->string('form_type', 10)->default('1');

            $table->string('session_id', 100)->nullable();
            $table->string('ip_address', 50)->nullable();

            $table->string('inv_status', 10)->default('0');
            $table->text('remarks')->nullable();

            // 🔹 INDEXES
            $table->index('doc_no');
            $table->index('itemCode');
            $table->index('i_BranchCode');
            $table->index('i_StoNo');
            $table->index('userId');

            // 🔹 COMPOSITE INDEX (very important 🚀)
            $table->index(['doc_no', 'itemCode']);
            $table->index(['doc_no', 'i_BranchCode']);

            // 🔹 FOREIGN KEYS
            $table->foreign('userId')
                ->references('id')
                ->on('users')
                ->nullOnDelete();

            // doc_no → m99_inventory_user se link
            $table->foreign('doc_no')
                ->references('doc_no')
                ->on('m99_inventory_user')
                ->cascadeOnDelete();
        });
    }
    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('m99_inventory');
    }
};
