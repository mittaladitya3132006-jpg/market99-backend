<?php
$rows = array_map('str_getcsv', file(storage_path('app/category_data.csv')));
array_shift($rows); // header line ignore

$insertData = [];
foreach ($rows as $row) {
    if (empty(trim($row[0] ?? ''))) continue;

    $insertData[] = [
        'Item_Number'   => trim($row[0]),
        'Category_Code' => trim($row[1]),
        'created_at'    => now(),
    ];
}

foreach (array_chunk($insertData, 500) as $chunk) {
    DB::connection('sqlsrv')->table('Category_Mst')->insert($chunk);
}

echo 'Inserted: ' . count($insertData) . ' rows';
