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
    Schema::table('shifts', function (Blueprint $table) {
        $table->string('branch_code')->after('terminal_id');
        $table->string('terminal_code')->after('branch_code');
    });
}

public function down(): void
{
    Schema::table('shifts', function (Blueprint $table) {
        $table->dropColumn(['branch_code', 'terminal_code']);
    });
}
};
