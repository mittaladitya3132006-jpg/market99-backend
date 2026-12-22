<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_user_sessions', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('user_id');
            $table->unsignedInteger('branch_code');
            $table->string('terminal_code', 10);
            $table->string('device_uid', 100);

            $table->string('fy_code', 10)->nullable();   // 2526 / 20252026 etc
            $table->string('fin_year', 10)->nullable();  // 2025-26

            $table->boolean('active')->default(true);
            $table->timestamp('last_seen_at')->nullable();

            $table->unsignedBigInteger('terminated_by_user_id')->nullable();
            $table->timestamp('terminated_at')->nullable();
            $table->string('terminated_from_terminal_code', 10)->nullable();

            $table->timestamps();

            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            $table->foreign('branch_code')
                ->references('branch_code')
                ->on('branches')
                ->cascadeOnDelete();

            $table->foreign('terminated_by_user_id')
                ->references('id')
                ->on('users')
                ->nullOnDelete();

            $table->index(['branch_code', 'active'], 'idx_sess_branch_active');
            $table->index(['branch_code', 'fy_code'], 'idx_sess_branch_fy');
            $table->index(['user_id', 'branch_code'], 'idx_sess_user_branch');
            $table->index(['user_id', 'active'], 'idx_sess_user_active');
            $table->index(['user_id', 'device_uid'], 'idx_sess_user_device');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_user_sessions');
    }
};
