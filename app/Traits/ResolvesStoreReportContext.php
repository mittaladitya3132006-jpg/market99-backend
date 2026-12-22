<?php

namespace App\Traits;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

trait ResolvesStoreReportContext
{
    protected function resolveReportContext(Request $request): array
    {
        $user = $request->user();

        if (!$user) {
            return [null, response()->json(['status' => false, 'message' => 'Unauthorized access'], 401)];
        }

        $isAdmin = DB::table('roles')
            ->where('id', $user->role_id)
            ->where('name', 'Super Admin')
            ->exists();

        $session = DB::table('pos_user_sessions')
            ->where('user_id', $user->id)
            ->where('active', 1)
            ->first();

        if ($session) {
            $fy = $session->fy_code;
        } elseif ($isAdmin) {
            $fy = $this->fyCodeFor(Carbon::now());
        } else {
            return [null, response()->json(['status' => false, 'message' => 'Session expired. Please login again.'], 401)];
        }

        return [[
            'user'     => $user,
            'is_admin' => $isAdmin,
            'fy'       => $fy,
            'head'     => "sl_head{$fy}",
            'txn'      => "sl_transaction{$fy}",
            'mpm'      => "sl_mpm{$fy}",
        ], null];
    }

    protected function fyCodeFor(Carbon $date): string
    {
        if ($date->month >= 4) {
            $start = $date->year;
            $end   = $date->year + 1;
        } else {
            $start = $date->year - 1;
            $end   = $date->year;
        }

        return "{$start}{$end}";
    }

    protected function parseBranchCodes(Request $request): array
    {
        $param = $request->input('branch_code');

        return ($param !== null && $param !== '')
            ? array_values(array_filter(array_map('trim', explode(',', $param))))
            : [];
    }

    protected function applyBranchFilter($query, array $branchCodes, string $column = 'h.branch_code')
    {
        if (!empty($branchCodes)) {
            $query->whereIn($column, $branchCodes);
        }

        return $query;
    }
}