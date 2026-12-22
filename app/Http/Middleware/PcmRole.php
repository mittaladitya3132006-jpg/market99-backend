<?php

namespace App\Http\Middleware;

use App\Exceptions\PcmException;
use Closure;
use Illuminate\Http\Request;

class PcmRole
{
    /**
     * Route pe asli role naam likhte hain, jaise: pcm.role:Store Manager  ya  pcm.role:Super Admin,Admin
     * Naam wahi hai jo tumhare roles.name mein hai (upper/lower case ka farq nahi padta).
     */
    public function handle(Request $request, Closure $next, string ...$roles)
    {
        $user = $request->attributes->get('pcm_user');
        $allowed = array_map(fn ($r) => strtolower(trim($r)), $roles);

        if (! $user || ! in_array(strtolower(trim((string) $user->ROLE)), $allowed, true)) {
            throw PcmException::forbidden('Your role cannot access this function');
        }

        return $next($request);
    }
}