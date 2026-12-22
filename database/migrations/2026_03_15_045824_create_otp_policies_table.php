<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('otp_policies', function (Blueprint $table) {
            $table->id();

            // GLOBAL or BRANCH
            $table->enum('scope_type', ['GLOBAL', 'BRANCH'])->default('GLOBAL');

            // GLOBAL => null
            // BRANCH => stores branch_code
            $table->unsignedInteger('scope_id')->nullable();

            $table->string('action_code', 50);
            $table->boolean('is_required')->default(false);
            $table->unsignedInteger('cooldown_seconds')->nullable();

            $table->unsignedBigInteger('updated_by')->nullable();

            $table->timestamps();

            $table->index(['scope_type', 'scope_id']);
            $table->index('action_code');

            $table->foreign('updated_by')
                ->references('id')
                ->on('users')
                ->nullOnDelete();

            $table->foreign('action_code')
                ->references('action_code')
                ->on('otp_actions')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('otp_policies');
    }
};
