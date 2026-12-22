<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('m99itemmaster', function (Blueprint $table) {

            $table->increments('id');

            $table->string('itemCodePrefix', 50);
            $table->string('itemCode', 100)->unique();
            $table->string('itemName', 200);
            $table->string('oldBarCode', 100)->index();
            $table->string('itemDesc', 500);
            $table->string('signage_desc', 256)->nullable();
            $table->string('printDesc', 250);

            $table->string('size', 50);
            $table->string('packing', 20);
            $table->string('innerPacking', 50);
            $table->string('cartonPacking', 50);

            $table->string('shadeName', 50);
            $table->string('shadeCode', 50);

            $table->string('supplierName', 100);
            $table->string('supplierCode', 100);

            $table->string('department', 100);
            $table->string('category', 100);
            $table->string('subCategory', 100);

            $table->string('material', 100);
            $table->string('brand', 150);
            $table->string('subClass', 100);

            $table->string('priceRange', 50);
            $table->string('gstCategory', 50);

            $table->integer('taxRate')->default(0);

            $table->string('powerPrice', 50);
            $table->string('activeInactive', 50);

            $table->string('launchMonth', 20);

            $table->decimal('basicRate', 10, 2)->default(0.00);
            $table->decimal('purchaseRate', 10, 2)->default(0.00);
            $table->decimal('saleRate', 10, 2)->default(0.00);
            $table->decimal('mrp', 10, 2)->default(0.00);

            $table->string('expImpSur', 30);
            $table->string('itemType', 30);

            $table->integer('hsn_code')->nullable();

            $table->string('CBM', 255)->nullable();
            $table->string('STORE_FORMAT', 50)->nullable();

            $table->string('fileName', 255)->nullable();
            $table->string('newfileName', 255)->nullable();

            $table->dateTime('created_on');

            $table->enum('status', ['Active', 'Inactive'])->index();

            $table->integer('status_1')->default(0)->nullable();

            $table->string('promo_type', 256)->nullable();
            $table->string('wms_dept', 256)->nullable();

            $table->integer('buy_permission')->default(0);
            $table->integer('Location_Permission')->default(0);

            $table->dateTime('updatedOn')->nullable()->index();
            $table->integer('updatedBy')->default(0)->nullable();

            $table->integer('Del_Time_By_Vendor')->default(15);
            $table->integer('Grn_Make_Time')->default(3);
            $table->integer('wh_stock_days')->default(0);

        });
    }

    public function down(): void
    {
        Schema::dropIfExists('m99itemmaster');
    }
};
