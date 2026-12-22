<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_terminals', function (Blueprint $table) {
            $table->id();

            $table->unsignedInteger('branch_code');

            // ✅ NEW COLUMN
            $table->unsignedBigInteger('user_id');

            $table->string('terminal_code', 10);
            $table->string('device_uid', 100);

            $table->boolean('active')->default(true);

            $table->timestamps();

            // 🔗 FK: branch
            $table->foreign('branch_code')
                ->references('branch_code')
                ->on('branches')
                ->cascadeOnDelete();

            // 🔗 FK: user
            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            // UNIQUE CONSTRAINTS
            $table->unique(['branch_code', 'device_uid'], 'uniq_branch_device');
            $table->unique(['branch_code', 'terminal_code'], 'uniq_branch_terminal');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_terminals');
    }
};