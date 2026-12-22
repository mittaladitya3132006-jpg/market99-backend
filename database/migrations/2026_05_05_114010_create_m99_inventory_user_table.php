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
Schema::create('m99_inventory_user', function (Blueprint $table) {
$table->id();

    $table->string('branchCode', 50)->nullable();
    $table->string('doc_no', 255);
    $table->string('sto_no', 100)->nullable();
    $table->string('sto_date', 255)->nullable();

    $table->string('auditor', 255)->nullable();
    $table->string('empId', 100)->nullable();

    $table->unsignedBigInteger('userid')->nullable();

    $table->boolean('status')->default(0);
    $table->boolean('inventory_status')->default(0);

    $table->dateTime('createdOn')->nullable();
    $table->dateTime('submission_on')->nullable();

    $table->longText('sentData')->nullable();

    // 🔹 Indexes
    $table->index('doc_no');
    $table->index('branchCode');
    $table->index('sto_no');
    $table->index('userid');

    // 🔹 Composite index (useful for queries)
    $table->index(['doc_no', 'branchCode']);

    // 🔹 Foreign Key (assuming users table exists)
    $table->foreign('userid')
          ->references('id')
          ->on('users')
          ->nullOnDelete(); // user delete ho to null ho jaye
});

}



    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('m99_inventory_user');
    }
};
