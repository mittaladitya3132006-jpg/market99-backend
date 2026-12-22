<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branches', function (Blueprint $table) {
            $table->id();

            // Business branch code (used for mapping/reference across modules)
            $table->unsignedInteger('branch_code')->unique();

            $table->string('branch_name');

            $table->string('short_name')->nullable();
            $table->string('wh_store_code')->nullable();

            $table->string('state')->nullable();
            $table->string('gst_state_code')->nullable();
            $table->string('city')->nullable();
            $table->string('pin_code')->nullable();

            $table->string('store_grade')->nullable();
            $table->string('grade')->nullable();

            $table->string('tax_region')->nullable();

            $table->string('gst_number')->nullable();
            $table->date('gst_date')->nullable();

            $table->string('accnt_name')->nullable();
            $table->string('accnt_user_code')->nullable();

            $table->string('branch_phone_number')->nullable();
            $table->string('mobile_no')->nullable();

            $table->text('address')->nullable();

            $table->unsignedInteger('pos_totp_required')->default(0);
            $table->date('opn_date')->nullable();
            $table->date('cls_date')->nullable();

            $table->timestamp('source_date_time')->nullable();

            $table->boolean('is_active')->default(true);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branches');
    }
};
