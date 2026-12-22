<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('branch_stock', function (Blueprint $table) {
            $table->id();

            $table->unsignedInteger('branch_code')->index();

            $table->string('item_code', 50)->index();

            $table->unsignedBigInteger('lot_code')->nullable()->index();
            $table->string('lot_number', 50)->nullable();
            $table->string('godown_name', 100)->nullable();

            $table->decimal('stock_qty', 18, 2)->default(0);
            $table->decimal('saleable_qty', 18, 2)->default(0);

            $table->decimal('lot_mrp', 18, 2)->nullable();
            $table->decimal('sale_rate', 18, 2)->nullable();

            $table->unsignedBigInteger('bin_code')->nullable();
            $table->string('bin_name', 100)->nullable();

            $table->timestamp('synced_at')->useCurrent();
            $table->timestamps();

            $table->unique(
                ['branch_code', 'item_code', 'lot_mrp', 'lot_code'],
                'uniq_branch_item_lot'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_stock');
    }
};
