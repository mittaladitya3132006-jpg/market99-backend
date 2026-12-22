<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('otp_actions', function (Blueprint $table) {
            $table->id();

            $table->string('action_code', 50)->unique();
            $table->string('label', 100);

            $table->string('ui_hint', 255)->nullable();
            $table->json('routes_json')->nullable();

            $table->string('description', 255)->nullable();
            $table->string('module', 50)->nullable();
            $table->string('risk_level', 20)->nullable(); // LOW / MED / HIGH

            $table->tinyInteger('is_active')->default(1);

            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();

            $table->timestamps();

            $table->index(['module', 'is_active']);

            $table->foreign('created_by')
                ->references('id')
                ->on('users')
                ->nullOnDelete();

            $table->foreign('updated_by')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('otp_actions');
    }
};
