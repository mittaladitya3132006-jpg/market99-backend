<?php

namespace App\Http\Controllers\Pcm;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuthController extends PcmController
{
    /** Logged-in POS user ka role (roles.name), store (branches) aur kya wo kisi store ka approver hai. */
    public function me(Request $request)
    {
        $u = $this->user($request);

        $store = $u->STORE_ID
            ? DB::table('branches')->where('id', $u->STORE_ID)
                ->first(['id as STORE_ID', 'branch_code as STORE_CODE', 'branch_name as STORE_NAME'])
            : null;

        return $this->ok([
            'user_id'     => $u->USER_ID,
            'name'        => $u->USER_NAME,
            'role'        => $u->ROLE,
            'store'       => $store,
            // Approver role se nahi, PCM_APPROVER_MAP se tay hota hai. Frontend isse Approvals menu dikhata hai.
            'is_approver' => DB::table('PCM_APPROVER_MAP')->where('APPROVER_USER_ID', $u->USER_ID)->exists(),
        ]);
    }
}