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
        Schema::create('stock_inward', function (Blueprint $table) {
            $table->id();
            $table->string('doc_no', 255);

            // 🔴 FIX datatype
            $table->unsignedBigInteger('user_id')->nullable();

            $table->string('sr', 250)->nullable();

            $table->string('fromBranchCode', 250)->nullable();
            $table->string('fromBranchName', 100)->nullable();

            $table->bigInteger('branchCode');
            $table->string('branchName', 250)->nullable();

            $table->string('stoNo', 100)->nullable();
            $table->string('stoDate', 50)->nullable();

            $table->string('department', 100)->nullable();
            $table->string('category', 100)->nullable();
            $table->string('subCategory', 100)->nullable();

            $table->string('itemDesc', 150)->nullable();
            $table->string('item_code', 100)->nullable();

            $table->bigInteger('stoQty');

            $table->string('saleRate', 100)->nullable();
            $table->string('mrp', 250)->nullable();

            $table->string('stiNo', 50)->nullable();
            $table->string('stiDate', 50)->nullable();
            $table->string('stiFinYear', 50)->nullable();

            $table->string('itemName', 250)->nullable();

            $table->string('code_Item_Salerate', 250)->nullable();
            $table->string('code_Item', 100)->nullable();

            $table->dateTime('uploadedOn')->nullable();
            $table->string('fileName', 250)->nullable();

            $table->enum('stoStatus', ['pending', 'completed'])->nullable();
            $table->integer('sentData')->default(0);

            // 🔹 INDEXES
            $table->index('doc_no');
            $table->index('item_code');
            $table->index('branchCode');
            $table->index('stoNo');
            $table->index('user_id');

            // 🔹 COMPOSITE INDEX
            $table->index(['doc_no', 'item_code']);
            $table->index(['branchCode', 'item_code']);

            // 🔹 FOREIGN KEYS
            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->nullOnDelete();

            // link with inventory user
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
        Schema::dropIfExists('stock_inward');
    }
};
