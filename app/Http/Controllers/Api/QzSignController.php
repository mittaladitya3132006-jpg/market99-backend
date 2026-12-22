<?php
// app/Http/Controllers/Api/QzSignController.php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class QzSignController extends Controller
{
    public function sign(Request $request)
    {
        $data = $request->input('data');

        if (!$data) {
            return response()->json(['signature' => '']);
        }

        $privateKeyPath = storage_path('app/qz/private-key.pem');

        if (!file_exists($privateKeyPath)) {
            return response()->json(['signature' => '']);
        }

        $privateKey = file_get_contents($privateKeyPath);
        openssl_sign($data, $signature, $privateKey, OPENSSL_ALGO_SHA512);

        return response()->json([
            'signature' => base64_encode($signature)
        ]);
    }
}