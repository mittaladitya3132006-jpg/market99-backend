<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_configs', function (Blueprint $table) {
            $table->id();

            // Unique code for system usage
            $table->string('api_code')->unique(); // ITEM_MASTER_SYNC, REG_OFFER_SYNC, WMS_STOCK_API

            // Display details
            $table->string('api_name');
            $table->text('description')->nullable();

            // Internal / External
            $table->enum('api_source_type', ['INTERNAL', 'EXTERNAL'])->default('EXTERNAL');

            // Endpoint details
            $table->string('base_url', 500);
            $table->string('endpoint_path', 500)->nullable(); // optional if base_url already full endpoint
            $table->string('http_method', 10)->default('GET');

            // Authentication type
            $table->enum('auth_type', [
                'NONE',
                'ACCESS_KEY',
                'BASIC',
                'BEARER',
                'API_KEY_HEADER',
                'API_KEY_QUERY'
            ])->default('NONE');

            // Auth credentials / config
            $table->string('access_key', 500)->nullable();
            $table->string('username', 255)->nullable();
            $table->string('password', 255)->nullable();
            $table->string('bearer_token', 1000)->nullable();

            // API key header/query support
            $table->string('api_key_name', 255)->nullable();   // e.g. x-api-key
            $table->string('api_key_value', 1000)->nullable();

            // Request config
            $table->integer('timeout_seconds')->default(300);
            $table->json('default_headers')->nullable();
            $table->json('default_query_params')->nullable();
            $table->json('default_body')->nullable();

            // Status / control
            $table->boolean('is_active')->default(true);

            // Audit
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();

            $table->timestamps();

            $table->index(['api_source_type', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_configs');
    }
};