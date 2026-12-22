<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_branch_roles', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('user_id');
            $table->unsignedInteger('branch_code');
            $table->unsignedBigInteger('role_id');

            $table->boolean('is_active')->default(true);
            $table->timestamp('assigned_at')->useCurrent();
            $table->timestamps();

            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            $table->foreign('branch_code')
                ->references('branch_code')
                ->on('branches')
                ->cascadeOnDelete();

            $table->foreign('role_id')
                ->references('id')
                ->on('roles');

            $table->index(['branch_code', 'role_id']);
            $table->index(['user_id', 'is_active']);

            // optional: same user + same branch + same role duplicate rows avoid karne ke liye
            $table->unique(['user_id', 'branch_code', 'role_id'], 'ubr_user_branch_role_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_branch_roles');
    }
};
