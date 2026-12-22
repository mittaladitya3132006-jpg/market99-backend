<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('otp_events', function (Blueprint $table) {
            $table->id();

            $table->unsignedInteger('branch_code');
            $table->string('action_code', 50);

            // who requested (cashier)
            $table->unsignedBigInteger('cashier_user_id');

            // who approved (store manager / area manager)
            $table->unsignedBigInteger('approved_by_user_id');

            // which approver slot used (1/2/..)
            $table->unsignedTinyInteger('priority_used')->nullable();

            $table->string('device_uid', 64)->nullable();

            // reference: invoice_no / return_id / refund_id etc.
            $table->string('ref_id', 80)->nullable();

            // extra details (amount, remarks, payload)
            $table->json('meta')->nullable();

            $table->timestamp('approved_at');
            $table->timestamps();

            $table->foreign('branch_code')
                ->references('branch_code')
                ->on('branches')
                ->cascadeOnDelete();

            $table->foreign('cashier_user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            $table->foreign('approved_by_user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            $table->index('branch_code');
            $table->index('action_code');
            $table->index('cashier_user_id');
            $table->index('approved_by_user_id');
            $table->index(['branch_code', 'action_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('otp_events');
    }
};
