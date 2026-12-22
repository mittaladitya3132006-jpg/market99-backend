<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_templates', function (Blueprint $table) {

            $table->id(); // bigint unsigned auto increment

            $table->string('template_name', 255);
            $table->string('template_type', 255)->default('invoice');
            $table->string('paper_size', 255)->default('70mm');

            $table->longText('html_template');

            $table->boolean('is_active')->default(1);

            $table->unsignedBigInteger('branch_id')->nullable();

            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_templates');
    }
};
