<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
   public function up()
    {
        Schema::create('sync_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('branch_code', 20);
            $table->string('sync_type', 50);        // item_master, stock, edc, scheme, branch
            $table->string('status', 20);           // success, failed, partial
            $table->integer('synced_count')->default(0);
            $table->integer('backend_total')->default(0);
            $table->boolean('count_mismatch')->default(false);
            $table->text('error_message')->nullable();
            $table->string('triggered_by', 20)->default('auto'); // auto, manual
            $table->timestamp('synced_at')->useCurrent();

            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['branch_code', 'sync_type']);
            $table->index('synced_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
    }
};
