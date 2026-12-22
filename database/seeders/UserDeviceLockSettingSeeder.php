<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class UserDeviceLockSettingSeeder extends Seeder
{
    public function run(): void
    {
        // Global default — sabke liye force terminate band
        DB::table('user_device_lock_settings')->updateOrInsert(
            ['user_id' => null, 'role_id' => null],
            [
                'can_force_terminate' => false,
                'allow_multi_device'  => false,
                'updated_at'          => now(),
                'created_at'          => now(),
            ]
        );

        // Example: Admin role (role_id = 1) ko allow karo
        // DB::table('user_device_lock_settings')->updateOrInsert(
        //     ['user_id' => null, 'role_id' => 1],
        //     ['can_force_terminate' => true, 'updated_at' => now(), 'created_at' => now()]
        // );

        // Example: Kisi specific user ko allow karo
        // DB::table('user_device_lock_settings')->updateOrInsert(
        //     ['user_id' => 5, 'role_id' => null],
        //     ['can_force_terminate' => true, 'updated_at' => now(), 'created_at' => now()]
        // );
    }
}