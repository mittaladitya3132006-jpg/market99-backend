<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mst_gst_lookup', function (Blueprint $table) {
            $table->id();

            // GSTIN Info
            $table->string('gstin', 15)->index();
            $table->boolean('is_valid')->default(false);

            // Company Details
            $table->string('pan', 10)->nullable()->index();
            $table->string('legal_name')->nullable();
            $table->string('trade_name')->nullable();
            $table->string('company_status', 50)->nullable();  // Active / Cancelled
            $table->string('gst_type', 50)->nullable();         // Regular / Composition etc
            $table->string('einvoice_status', 10)->nullable();  // Yes / No

            // State Info
            $table->string('state')->nullable();                // "07 - Delhi DL"
            $table->string('state_code', 5)->nullable();        // "07"
            $table->string('state_name', 100)->nullable();      // "Delhi"
            $table->string('state_alpha_code', 5)->nullable();  // "DL"

            // Dates
            $table->date('registration_date')->nullable();
            $table->date('cancellation_date')->nullable();

            // Full Raw Response
            $table->longText('response')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mst_gst_lookup');
    }
};