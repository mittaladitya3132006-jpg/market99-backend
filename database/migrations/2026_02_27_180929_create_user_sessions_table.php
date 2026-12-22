<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
  public function up(): void {
    Schema::create('user_sessions', function (Blueprint $t) {
      $t->id();
      $t->unsignedBigInteger('user_id');
      $t->string('device_uid', 64);
      $t->string('session_key', 80); // random
      $t->boolean('active')->default(true);
      $t->timestamp('last_seen_at')->nullable();
      $t->timestamp('terminated_at')->nullable();
      $t->unsignedBigInteger('terminated_by_user_id')->nullable();
      $t->timestamps();

      $t->index(['user_id', 'active']);
      $t->unique(['user_id', 'device_uid']);
    });
  }

  public function down(): void {
    Schema::dropIfExists('user_sessions');
  }
};