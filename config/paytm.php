<?php
return [
    'merchant_key' => env('PAYTM_MERCHANT_KEY'),
    'base_prod'    => env('PAYTM_BASE_PROD'),
    'channel_id' => env('PAYTM_ECR_CHANNEL_ID', 'EDC'),
    'version'      => env('PAYTM_ECR_VERSION', '3.043.001'),
];