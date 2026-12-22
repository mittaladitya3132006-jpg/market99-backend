<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('m99_reg_offer', function (Blueprint $table) {
            $table->id();

            $table->integer('schm_type')->nullable(); // ✅ INTEGER
            $table->string('schm_camp_nm', 100)->nullable();
            $table->string('schm_camp_grp', 100)->nullable();
            $table->string('itm_code', 100)->nullable();

            $table->date('start_date')->nullable();
            $table->string('start_day', 30)->nullable();
            $table->date('end_date')->nullable();
            $table->string('end_day', 30)->nullable();
            

            $table->enum('regStatus', [
                'pending',
                'inactive',
                'approved',
                'active',
                'unapproved',
                'cancelled'
            ])->default('pending');

            $table->timestamps();

            $table->index('itm_code');
            $table->index('regStatus');
            $table->string('group_name', 255)->nullable();
        });

    }

    public function down(): void
    {
        Schema::dropIfExists('m99_reg_offer');
    }
};

