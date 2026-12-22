<?php

namespace App\Http\Middleware;

use App\Exceptions\PcmException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PcmAuthenticate
{
    public function handle(Request $request, Closure $next)
    {
        // POS ka Sanctum token (Authorization: Bearer ...) hi PCM ke liye bhi chalta hai.
        $posUser = $request->user('sanctum');
        if (! $posUser) {
            throw new PcmException('UNAUTHENTICATED', 'Login required', 401);
        }

        // User aur uska role, seedha users + roles tables se.
        $u = DB::table('users as u')
            ->leftJoin('roles as r', 'r.id', '=', 'u.role_id')
            ->where('u.id', $posUser->getAuthIdentifier())
            ->first([
                'u.id as USER_ID', 'u.user_uid as POS_USER_ID', 'u.name as USER_NAME', 'u.email as EMAIL',
                'u.is_active', 'r.name as ROLE',
            ]);

        if (! $u || (int) $u->is_active !== 1 || ! $u->ROLE) {
            throw new PcmException('NO_PCM_ACCESS', 'Your account is inactive or has no role', 403);
        }

        // Store Manager ka store: user_branch_roles mein jis branch pe wo assigned hai (branches.id).
        $u->STORE_ID = null;
        if ($u->ROLE === 'Store Manager') {
            $storeId = DB::table('user_branch_roles as ubr')
                ->join('roles as r', 'r.id', '=', 'ubr.role_id')
                ->join('branches as b', 'b.branch_code', '=', 'ubr.branch_code')
                ->where('ubr.user_id', $u->USER_ID)
                ->where('ubr.is_active', 1)
                ->where('r.name', 'Store Manager')
                ->value('b.id');

            if (! $storeId) {
                throw new PcmException('NO_STORE', 'No branch is assigned to this Store Manager', 403);
            }
            $u->STORE_ID = (int) $storeId;
        }

        $request->attributes->set('pcm_user', $u);

        return $next($request);
    }
}