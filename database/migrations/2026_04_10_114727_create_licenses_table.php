<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Licenses table
        Schema::create('licenses', function (Blueprint $table) {
            $table->id();
            $table->string('license_key')->unique();
            $table->string('device_id')->nullable();
            $table->string('device_name')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('customer_email')->nullable();
            $table->string('customer_phone')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('last_validated_at')->nullable();
            $table->integer('validation_count')->default(0);
            $table->integer('renewal_count')->default(0);
            $table->string('license_type')->default('standard');
            $table->text('notes')->nullable();
            $table->timestamps();
            
            // Indexes for better performance
            $table->index('license_key');
            $table->index('device_id');
            $table->index('expires_at');
            $table->index('is_active');
            $table->index('license_type');
        });

        // License history table
        Schema::create('license_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('license_id')->constrained()->onDelete('cascade');
            $table->string('action');
            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->json('details')->nullable();
            $table->timestamps();
            
            // Indexes
            $table->index('action');
            $table->index('created_at');
            $table->index(['license_id', 'action']);
        });

        // License renewals table (separate for detailed renewal tracking)
        Schema::create('license_renewals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('license_id')->constrained()->onDelete('cascade');
            $table->integer('duration_months');
            $table->timestamp('old_expiry_date')->nullable();
            $table->timestamp('new_expiry_date')->nullable(); // Changed to nullable
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->string('payment_method')->nullable();
            $table->string('transaction_id')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            
            // Indexes
            $table->index('license_id');
            $table->index('created_at');
        });

        // License activations table (for tracking device changes)
        Schema::create('license_activations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('license_id')->constrained()->onDelete('cascade');
            $table->string('device_id');
            $table->string('device_name')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->boolean('is_active')->default(true);
            
            // Indexes
            $table->index('license_id');
            $table->index('device_id');
            $table->index('is_active');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('license_activations');
        Schema::dropIfExists('license_renewals');
        Schema::dropIfExists('license_histories');
        Schema::dropIfExists('licenses');
    }
};