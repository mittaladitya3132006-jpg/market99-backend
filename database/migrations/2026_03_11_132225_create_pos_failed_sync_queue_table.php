<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_failed_sync_queue', function (Blueprint $table) {
            $table->id();
            $table->string('local_queue_id', 100)->nullable();
            $table->string('ref_id');
            $table->string('type', 50)->default('transaction');
            $table->longText('payload');
            $table->string('local_status', 50)->nullable();
            $table->integer('retry_count')->default(0);
            $table->text('error_message')->nullable();

            $table->string('branch_code')->nullable();
            $table->string('terminal_code')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('invoice_no')->nullable();

            $table->string('failed_reason')->nullable();
            $table->string('archived_from_device_uid')->nullable();

            $table->timestamp('archived_at')->nullable()->useCurrent();
            $table->timestamps();

            $table->index('ref_id');
            $table->index('invoice_no');
            $table->index('branch_code');
            $table->index('archived_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_failed_sync_queue');
    }
};