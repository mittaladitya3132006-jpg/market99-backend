<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mst_edc', function (Blueprint $table) {
            $table->id();

            $table->unsignedInteger('branch_code');
            $table->string('terminal_code', 20)->nullable();

            $table->string('provider', 100)->nullable();
            $table->string('terminal_name', 100)->nullable();

            $table->string('tid', 50);
            $table->string('mid', 50);
            $table->string('merchant_key', 255)->nullable();
            $table->string('vpa', 150)->nullable();

            $table->boolean('is_active')->default(true);

            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();

            $table->timestamps();

            $table->foreign('branch_code')
                ->references('branch_code')
                ->on('branches')
                ->cascadeOnDelete();

            $table->foreign('created_by')
                ->references('id')
                ->on('users')
                ->nullOnDelete();

            $table->foreign('updated_by')
                ->references('id')
                ->on('users')
                ->nullOnDelete();

            $table->index('branch_code');
            $table->index(['branch_code', 'terminal_code']);
            $table->unique(['branch_code', 'tid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mst_edc');
    }
};
