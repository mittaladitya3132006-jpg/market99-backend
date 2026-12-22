<?php

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],


    'allowed_origins' => [
        'http://localhost:5173',  
        'http://localhost:3000',   
        'https://market99pos.com',
        'http://10.1.50.197', 
    ],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    
    'supports_credentials' => true,

];