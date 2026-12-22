<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_otp_approvers', function (Blueprint $table) {
            $table->id();

            $table->unsignedInteger('branch_code');
            $table->unsignedBigInteger('approver_user_id');
            $table->tinyInteger('priority'); // 1 = primary, 2 = fallback
            $table->boolean('is_active')->default(true);

            $table->timestamps();

            $table->foreign('branch_code')
                ->references('branch_code')
                ->on('branches')
                ->cascadeOnDelete();

            $table->foreign('approver_user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            $table->index('branch_code');
            $table->index('approver_user_id');
            $table->index(['branch_code', 'priority']);
            $table->index(['branch_code', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_otp_approvers');
    }
};
