<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mst_fin_year', function (Blueprint $table) {
            $table->id();

            // FY code: "20252026", "20262027" ...
            $table->string('fy_code', 8)->unique();

            // Display label: "FY 2025-26" (optional)
            $table->string('label', 20)->nullable();

            $table->date('start_date')->index();  // 2025-04-01
            $table->date('end_date')->index();    // 2026-03-31

            $table->boolean('is_active')->default(true)->index();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_years');
    }
};