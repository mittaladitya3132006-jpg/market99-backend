<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MenuSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('menus')->insert([
            ['id' => 1, 'name' => 'Dashboard', 'route' => '/dashboard', 'parent_id' => null, 'order' => 1],
            ['id' => 2, 'name' => 'Sales', 'route' => '/sales', 'parent_id' => null, 'order' => 2],
            ['id' => 3, 'name' => 'New Sale', 'route' => '/sales/new', 'parent_id' => 2, 'order' => 1],
            ['id' => 4, 'name' => 'Reports', 'route' => '/sales/reports', 'parent_id' => 2, 'order' => 2],
            ['id' => 5, 'name' => 'Inventory', 'route' => '/inventory', 'parent_id' => null, 'order' => 3],
            ['id' => 6, 'name' => 'Stock List', 'route' => '/inventory/stock', 'parent_id' => 5, 'order' => 1],
        ]);
    }
}
