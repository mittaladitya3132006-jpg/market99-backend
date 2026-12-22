<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mst_gst_lookup_addresses', function (Blueprint $table) {
            $table->id();

            $table->foreignId('gst_lookup_id')
                  ->constrained('mst_gst_lookup')
                  ->onDelete('cascade');

            // pradr = Principal Address, adadr = Additional Address
            $table->enum('address_type', ['pradr', 'adadr'])->index();

            // Address Fields (from response)
            $table->text('addr')->nullable();           // full address string
            $table->string('addr1')->nullable();
            $table->string('addr2')->nullable();
            $table->string('loc')->nullable();
            $table->string('street')->nullable();
            $table->string('city')->nullable();
            $table->string('district')->nullable();
            $table->string('pincode', 10)->nullable();
            $table->string('pinc', 10)->nullable();
            $table->string('building_number')->nullable();
            $table->string('building_name')->nullable();
            $table->string('floor_number')->nullable();
            $table->string('locality')->nullable();
            $table->string('landmark')->nullable();
            $table->string('state_in_address')->nullable();
            $table->string('latitude')->nullable();
            $table->string('longitude')->nullable();
            $table->string('geocode_level', 10)->nullable(); // NA / ROOFTOP etc

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mst_gst_lookup_addresses');
    }
};