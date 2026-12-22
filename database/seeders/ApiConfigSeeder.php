<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ApiConfigSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('api_configs')->updateOrInsert(
            ['api_code' => 'REG_OFFER_SYNC'],
            [
                'api_name' => 'Regular Offer Sync',
                'description' => 'External API for regular offer master full snapshot sync',
                'api_source_type' => 'EXTERNAL',
                'base_url' => 'https://market99.tech',
                'endpoint_path' => 'api/reg_offer',
                'http_method' => 'GET',
                'auth_type' => 'ACCESS_KEY',
                'access_key' => '78f4d7d2-86b2-418e-b78c-482fadc4605e',
                'username' => null,
                'password' => null,
                'bearer_token' => null,
                'api_key_name' => null,
                'api_key_value' => null,
                'timeout_seconds' => 300,
                'default_headers' => json_encode([
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ]),
                'default_query_params' => null,
                'default_body' => null,
                'is_active' => 1,
                'created_by' => null,
                'updated_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        DB::table('api_configs')->updateOrInsert(
            ['api_code' => 'ITEM_MASTER_SYNC'],
            [
                'api_name' => 'Item Master Sync',
                'description' => 'External API for item master full snapshot sync',
                'api_source_type' => 'EXTERNAL',
                'base_url' => 'https://market99.tech',
                'endpoint_path' => 'api/item_master',
                'http_method' => 'POST',
                'auth_type' => 'ACCESS_KEY',
                'access_key' => '78f4d7d2-86b2-418e-b78c-482fadc4605e',
                'username' => null,
                'password' => null,
                'bearer_token' => null,
                'api_key_name' => null,
                'api_key_value' => null,
                'timeout_seconds' => 600,
                'default_headers' => json_encode([
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ]),
                'default_query_params' => null,
                'default_body' => null,
                'is_active' => 1,
                'created_by' => null,
                'updated_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }
}