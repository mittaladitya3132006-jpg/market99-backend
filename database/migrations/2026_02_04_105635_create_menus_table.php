<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menus', function (Blueprint $table) {
            $table->id();

            $table->string('name', 255);
            $table->string('icon', 50)->nullable();
            $table->string('route', 255)->nullable();

            $table->foreignId('parent_id')
                ->nullable()
                ->constrained('menus')
                ->onDelete('cascade');

            $table->integer('sort_order')->default(0);
            $table->integer('is_active')->default(0);
            $table->boolean('show_in_menu')->default(true);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menus');
    }
};