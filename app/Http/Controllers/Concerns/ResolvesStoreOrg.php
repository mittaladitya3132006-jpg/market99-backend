<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Store org resolve + lock, aur receipt tables ka MSSQL connection — dono store receipt controllers me common */
trait ResolvesStoreOrg
{
    protected function resolveOrg(Request $request): string
    {
        $locked = $this->lockedOrg($request);
        // GET me query string, POST me JSON body — input() dono padhta hai
        $org    = strtoupper(trim((string) ($locked ?? $request->input('org', ''))));

        abort_unless(preg_match('/^[A-Z0-9_]{2,18}$/', $org), 422, 'A valid branch (Oracle org code) is required');
        abort_if($locked && $org !== $locked, 403, 'You can only access shipments of your own branch');

        return $org;
    }

    /**
     * Store user → uski branch ka Oracle org code (fixed). Admin (branch null) → null = saari branches.
     * Path config se: wms.user_org_path, e.g. "branch.oracle_org_code" (login response wala branch object)
     */
    protected function lockedOrg(Request $request): ?string
    {
        $user = $request->user();
        if (!$user) return null;

        $code = data_get($user, config('wms.user_org_path', 'branch.oracle_org_code'));
        return $code ? strtoupper(trim((string) $code)) : null;
    }

    protected function db(): \Illuminate\Database\Connection
    {
        return DB::connection(config('wms.receipt_connection', 'sqlsrv'));
    }

        /**
     * "Kisne kiya" columns (created_by, received_by, scanned_by, ...) me user ki ID (BIGINT) jaati hai.
     * Naam sirf dikhate waqt users table se (userNames()).
     */
    protected function userLabel(Request $request): ?int
    {
        $id = $request->user()?->id;
        return $id ? (int) $id : null;
    }

    /** [user_id => naam] — ek query me; user na mile to "User #id" */
    protected function userNames(iterable $ids): array
    {
        $ids = collect($ids)->flatten()->filter(fn ($x) => is_numeric($x) && (int) $x > 0)->map(fn ($x) => (int) $x)->unique()->values();
        if ($ids->isEmpty()) return [];

        static $cache = [];
        $missing = $ids->reject(fn ($id) => array_key_exists($id, $cache));
        if ($missing->isNotEmpty()) {
            try {
                $model = config('auth.providers.users.model', \App\Models\User::class);
                foreach ($missing->chunk(1000) as $chunk) {
                    $model::query()->whereIn('id', $chunk->all())->get(['id', 'name', 'email'])
                        ->each(function ($u) use (&$cache) { $cache[(int) $u->id] = trim((string) $u->name) ?: $u->email; });
                }
            } catch (\Throwable) {
                // users table na mile — "User #id" dikhega
            }
        }

        return $ids->mapWithKeys(fn ($id) => [$id => $cache[$id] ?? "User #{$id}"])->all();
    }
}