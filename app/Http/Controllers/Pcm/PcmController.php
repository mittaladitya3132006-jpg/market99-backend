<?php

namespace App\Http\Controllers\Pcm;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

abstract class PcmController extends Controller
{
    protected function user(Request $request): object
    {
        return $request->attributes->get('pcm_user');
    }

    protected function ok(mixed $data = null, int $status = 200)
    {
        return response()->json(['data' => $data], $status);
    }
}
