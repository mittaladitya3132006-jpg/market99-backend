<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class OtpActionsSeeder extends Seeder
{
    public function run(): void
    {
        $rows = [
            ['action_code' => 'POS_OPEN',          'label' => 'POS Open',          'module' => 'POS', 'description' => 'OTP before opening POS screen'],
            ['action_code' => 'SALE_RETURN',       'label' => 'Sale Return',       'module' => 'POS', 'description' => 'OTP for processing sale return'],
            ['action_code' => 'PAYMENT_REFUND',    'label' => 'Payment Refund',    'module' => 'POS', 'description' => 'OTP for refund'],
            ['action_code' => 'VOID_BILL',         'label' => 'Void Bill',         'module' => 'POS', 'description' => 'OTP for cancel/void bill'],
            ['action_code' => 'DISCOUNT_OVERRIDE', 'label' => 'Discount Override', 'module' => 'POS', 'description' => 'OTP for manual discount'],
            ['action_code' => 'RATE_OVERRIDE',     'label' => 'Rate Override',     'module' => 'POS', 'description' => 'OTP for manual rate change'],
        ];

        foreach ($rows as $r) {
            DB::table('otp_actions')->updateOrInsert(
                ['action_code' => $r['action_code']],
                [
                    'label' => $r['label'],
                    'module' => $r['module'],
                    'description' => $r['description'],
                    'is_active' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}