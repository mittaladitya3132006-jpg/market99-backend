<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_series', function (Blueprint $table) {
            $table->id();

            $table->unsignedInteger('branch_code');
            $table->string('terminal_code', 10);
            $table->string('fy_code', 10);
            $table->unsignedBigInteger('user_id');

            // NEW COLUMNS
            $table->unsignedBigInteger('doc_type')->default(1);
            $table->text('mod')->nullable();

            $table->unsignedBigInteger('current_number')->default(0);

            $table->timestamps();

            $table->foreign('branch_code')
                ->references('branch_code')
                ->on('branches')
                ->cascadeOnDelete();

            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            $table->unique(
                ['branch_code', 'terminal_code', 'fy_code', 'user_id'],
                'uniq_invoice_series_final'
            );

            $table->index(['branch_code', 'terminal_code']);
            $table->index(['user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_series');
    }
};