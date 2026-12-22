<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('mail_reports', function (Blueprint $table) {

            $table->id();

            $table->string('report_key')->unique();

            $table->string('report_name');

            $table->string('mail_group')->nullable();

            $table->string('from_email')->nullable();

            $table->string('from_name')->nullable();

            $table->longText('recipients');

            $table->longText('cc')->nullable();

            $table->longText('bcc')->nullable();

            $table->string('subject');

            $table->boolean('is_active')->default(1);

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mail_reports');
    }
};
