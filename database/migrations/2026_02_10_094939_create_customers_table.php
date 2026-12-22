<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();

            $table->string('customer_code', 50)->unique();
            $table->enum('customer_type', ['walkin', 'retail', 'business'])
                  ->default('walkin');

            $table->string('name');
            $table->string('mobile', 15)->nullable()->index();
            $table->string('email')->nullable();

            $table->string('company_name')->nullable();
            $table->string('gstin', 20)->nullable()->index();
            $table->string('pan', 20)->nullable();

            $table->boolean('is_active')->default(true);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
