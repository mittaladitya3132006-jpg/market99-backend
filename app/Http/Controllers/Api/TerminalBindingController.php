<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TerminalBindingController extends Controller
{
    // ── Helpers ───────────────────────────────────────────────────────────
    private function nowStr(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    private function normalizeFingerprint(?string $fp): string
    {
        return strtolower(trim((string) $fp));
    }

    /**
     * Same hierarchy as the login flags: user -> role -> global.
     * FAIL-CLOSED: any error or missing setting -> false.
     */
    private function canManage($user): bool
    {
        try {
            if (!$user) {
                return false;
            }

            $userSetting = DB::table('user_device_lock_settings')
                ->where('user_id', $user->id)
                ->whereNull('role_id')
                ->first();

            if ($userSetting !== null) {
                return (bool) $userSetting->can_manage_terminal_binding;
            }

            if ($user->role_id) {
                $roleSetting = DB::table('user_device_lock_settings')
                    ->whereNull('user_id')
                    ->where('role_id', $user->role_id)
                    ->first();

                if ($roleSetting !== null) {
                    return (bool) $roleSetting->can_manage_terminal_binding;
                }
            }

            $global = DB::table('user_device_lock_settings')
                ->whereNull('user_id')
                ->whereNull('role_id')
                ->first();

            return $global ? (bool) $global->can_manage_terminal_binding : false;
        } catch (\Throwable $e) {
            Log::warning('[TerminalBinding] permission check failed (fail-closed)', [
                'user_id' => $user->id ?? null,
                'error'   => $e->getMessage(),
            ]);
            return false;
        }
    }

    private function denyUnlessAllowed(Request $request)
    {
        if (!$this->canManage($request->user())) {
            return response()->json([
                'message' => 'You are not allowed to manage terminal bindings.',
                'code'    => 'FORBIDDEN',
            ], 403);
        }
        return null;
    }

    /**
     * Close the user's ACTIVE sessions that were started from the given machine(s).
     * The next ping from that machine gets 401 SESSION_TERMINATED, so the user is
     * sent back to the login screen.
     *
     * The admin's own current session (same user + same X-Device-UID) is never closed,
     * so an admin cannot cut the branch they are sitting on.
     *
     * Never throws: the binding change has already been saved, so a failure here is
     * only logged.
     */
    private function terminateSessions(Request $request, int $userId, array $fingerprints, int $actorId): array
    {
        $result = ['closed' => 0, 'skipped_current' => false];

        try {
            $targets = array_values(array_filter(array_map(
                fn ($f) => $this->normalizeFingerprint($f),
                $fingerprints
            )));
            if (!$targets) {
                return $result;
            }

            $currentDevice = trim((string) $request->header('X-Device-UID', ''));
            $now           = $this->nowStr();

            $sessions = DB::table('user_sessions')
                ->where('user_id', $userId)
                ->where('active', 1)
                ->get(['id', 'device_uid', 'terminal_fingerprint']);

            $ids     = [];
            $devices = [];

            foreach ($sessions as $s) {
                if (!in_array($this->normalizeFingerprint($s->terminal_fingerprint), $targets, true)) {
                    continue;
                }
                if ($userId === $actorId && $currentDevice !== '' && (string) $s->device_uid === $currentDevice) {
                    $result['skipped_current'] = true;
                    continue;
                }
                $ids[]     = $s->id;
                $devices[] = $s->device_uid;
            }

            if ($ids) {
                DB::table('user_sessions')
                    ->whereIn('id', $ids)
                    ->update([
                        'active'                => 0,
                        'terminated_by_user_id' => $actorId,
                        'terminated_at'         => $now,
                        'updated_at'            => $now,
                    ]);

                DB::table('pos_user_sessions')
                    ->where('user_id', $userId)
                    ->where('active', 1)
                    ->whereIn('device_uid', $devices)
                    ->update([
                        'active'                => 0,
                        'terminated_by_user_id' => $actorId,
                        'terminated_at'         => $now,
                        'updated_at'            => $now,
                    ]);

                $result['closed'] = count($ids);
            }

            Log::info('[TerminalBinding] sessions terminated', [
                'actor_id'        => $actorId,
                'user_id'         => $userId,
                'fingerprints'    => $targets,
                'closed'          => $result['closed'],
                'skipped_current' => $result['skipped_current'],
            ]);
        } catch (\Throwable $e) {
            Log::warning('[TerminalBinding] session termination failed', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
        }

        return $result;
    }

    // ── GET /terminal-binding/attempts ────────────────────────────────────
    // Query params (all optional): user_id, reason, days (1-90, default 7), limit (1-500, default 100)
    public function attempts(Request $request)
    {
        if ($deny = $this->denyUnlessAllowed($request)) {
            return $deny;
        }

        $limit = min(max((int) $request->query('limit', 100), 1), 500);
        $days  = min(max((int) $request->query('days', 7), 1), 90);

        $q = DB::table('terminal_login_attempts as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.created_at', '>=', Carbon::now()->subDays($days)->format('Y-m-d H:i:s'))
            ->select(
                'a.id',
                'a.user_id',
                'u.user_uid',
                'u.name as user_name',
                'a.terminal_fingerprint',
                'a.device_uid',
                'a.branch_code',
                'a.ip_address',
                'a.reason',
                'a.created_at'
            );

        if ($request->filled('user_id')) {
            $q->where('a.user_id', (int) $request->query('user_id'));
        }
        if ($request->filled('reason')) {
            $q->where('a.reason', strtoupper(trim((string) $request->query('reason'))));
        }

        $rows = $q->orderByDesc('a.id')->limit($limit)->get();

        $userIds  = $rows->pluck('user_id')->unique()->values()->all();
        $bindings = $userIds
            ? DB::table('user_terminal_bindings')
                ->whereIn('user_id', $userIds)
                ->get(['user_id', 'terminal_fingerprint', 'is_active'])
            : collect();

        $rows = $rows->map(function ($r) use ($bindings) {
            $fp   = $this->normalizeFingerprint($r->terminal_fingerprint);
            $mine = $bindings->where('user_id', $r->user_id);

            // Attempts without a fingerprint can never be approved
            $r->approvable      = $fp !== '';
            $r->already_allowed = $fp !== '' && $mine->contains(
                fn ($b) => (int) $b->is_active === 1
                    && $this->normalizeFingerprint($b->terminal_fingerprint) === $fp
            );
            $r->active_bindings = $mine->filter(fn ($b) => (int) $b->is_active === 1)->count();
            return $r;
        });

        return response()->json([
            'status' => true,
            'count'  => $rows->count(),
            'data'   => $rows,
        ]);
    }

    // ── GET /terminal-binding/bindings ────────────────────────────────────
    // Query params (all optional): search (user_uid/name), user_id, status (active|inactive), limit (1-500, default 200)
    public function bindings(Request $request)
    {
        if ($deny = $this->denyUnlessAllowed($request)) {
            return $deny;
        }

        $limit = min(max((int) $request->query('limit', 200), 1), 500);

        $q = DB::table('user_terminal_bindings as b')
            ->join('users as u', 'u.id', '=', 'b.user_id')
            ->leftJoin('roles as r', 'r.id', '=', 'u.role_id')
            ->leftJoin('users as bu', 'bu.id', '=', 'b.bound_by_user_id')
            ->select(
                'b.id',
                'b.user_id',
                'u.user_uid',
                'u.name as user_name',
                'r.name as role_name',
                'b.terminal_fingerprint',
                'b.label',
                'b.is_active',
                'b.created_at',
                'b.updated_at',
                'bu.user_uid as bound_by'
            )
            ->addSelect(DB::raw(
                "(SELECT MAX(s.last_seen_at) FROM user_sessions s
                  WHERE s.user_id = b.user_id AND s.terminal_fingerprint = b.terminal_fingerprint) AS last_seen_at"
            ));

        if ($request->filled('user_id')) {
            $q->where('b.user_id', (int) $request->query('user_id'));
        }
        if ($request->filled('search')) {
            $s = '%' . trim((string) $request->query('search')) . '%';
            $q->where(function ($w) use ($s) {
                $w->where('u.user_uid', 'like', $s)->orWhere('u.name', 'like', $s);
            });
        }
        if ($request->filled('status')) {
            $q->where('b.is_active', $request->query('status') === 'active' ? 1 : 0);
        }

        $rows = $q->orderBy('b.user_id')->orderByDesc('b.is_active')->orderByDesc('b.id')
            ->limit($limit)->get()
            ->map(function ($r) {
                $r->is_active = (int) $r->is_active === 1;
                return $r;
            });

        return response()->json([
            'status' => true,
            'count'  => $rows->count(),
            'data'   => $rows,
        ]);
    }

    // ── POST /terminal-binding/approve ────────────────────────────────────
    // Body: attempt_id (required), keep_existing (bool, default false), label (optional)
    // keep_existing=false -> user's old active bindings are deactivated (machine replace)
    //                        and their running sessions are closed
    // keep_existing=true  -> new machine is added as an additional allowed machine
    public function approve(Request $request)
    {
        if ($deny = $this->denyUnlessAllowed($request)) {
            return $deny;
        }

        $data = $request->validate([
            'attempt_id'    => 'required|integer',
            'keep_existing' => 'nullable|boolean',
            'label'         => 'nullable|string|max:100',
        ]);

        $attempt = DB::table('terminal_login_attempts')->where('id', $data['attempt_id'])->first();
        if (!$attempt) {
            return response()->json(['message' => 'Attempt not found.', 'code' => 'ATTEMPT_NOT_FOUND'], 404);
        }

        $fp = $this->normalizeFingerprint($attempt->terminal_fingerprint);
        if ($fp === '') {
            return response()->json([
                'message' => 'This attempt has no fingerprint, so it cannot be approved. Ask the user to login again with the Print Service running.',
                'code'    => 'NO_FINGERPRINT',
            ], 422);
        }

        $userId      = (int) $attempt->user_id;
        $actorId     = (int) $request->user()->id;
        $keep        = (bool) ($data['keep_existing'] ?? false);
        $label       = $data['label'] ?? 'approved by admin';
        $deactivated = 0;
        $closedFps   = [];
        $now         = $this->nowStr();

        try {
            DB::transaction(function () use ($userId, $fp, $actorId, $keep, $label, $now, &$deactivated, &$closedFps) {
                if (!$keep) {
                    $old = DB::table('user_terminal_bindings')
                        ->where('user_id', $userId)
                        ->where('is_active', 1)
                        ->where('terminal_fingerprint', '<>', $fp)
                        ->get(['id', 'terminal_fingerprint']);

                    if ($old->isNotEmpty()) {
                        $closedFps   = $old->pluck('terminal_fingerprint')->all();
                        $deactivated = DB::table('user_terminal_bindings')
                            ->whereIn('id', $old->pluck('id')->all())
                            ->update([
                                'is_active'  => 0,
                                'updated_at' => $now,
                            ]);
                    }
                }

                $existing = DB::table('user_terminal_bindings')
                    ->where('user_id', $userId)
                    ->where('terminal_fingerprint', $fp)
                    ->first();

                if ($existing) {
                    DB::table('user_terminal_bindings')
                        ->where('id', $existing->id)
                        ->update([
                            'is_active'        => 1,
                            'label'            => $label,
                            'bound_by_user_id' => $actorId,
                            'updated_at'       => $now,
                        ]);
                } else {
                    DB::table('user_terminal_bindings')->insert([
                        'user_id'              => $userId,
                        'terminal_fingerprint' => $fp,
                        'label'                => $label,
                        'is_active'            => 1,
                        'bound_by_user_id'     => $actorId,
                        'created_at'           => $now,
                        'updated_at'           => $now,
                    ]);
                }
            });
        } catch (\Throwable $e) {
            Log::error('[TerminalBinding] approve failed', [
                'attempt_id' => $data['attempt_id'],
                'error'      => $e->getMessage(),
            ]);
            return response()->json([
                'message' => 'Could not save the binding. Please try again.',
                'code'    => 'BIND_FAILED',
            ], 500);
        }

        // Replaced machines: close the sessions still running on them
        $sessions = $closedFps
            ? $this->terminateSessions($request, $userId, $closedFps, $actorId)
            : ['closed' => 0, 'skipped_current' => false];

        Log::info('[TerminalBinding] approved', [
            'actor_id'        => $actorId,
            'user_id'         => $userId,
            'fingerprint'     => $fp,
            'replaced'        => !$keep,
            'deactivated'     => $deactivated,
            'sessions_closed' => $sessions['closed'],
        ]);

        return response()->json([
            'status'                  => true,
            'message'                 => 'Terminal bound to user.',
            'user_id'                 => $userId,
            'terminal_fingerprint'    => $fp,
            'old_bindings_disabled'   => $deactivated,
            'sessions_closed'         => $sessions['closed'],
            'skipped_current_session' => $sessions['skipped_current'],
        ]);
    }

    // ── POST /terminal-binding/status ─────────────────────────────────────
    // Body: binding_id (required), is_active (required, bool), terminate_sessions (optional bool, default true)
    // Allowed / Not allowed toggle for one machine of one user.
    // Not allowed + terminate_sessions -> sessions running from that machine are closed too.
    public function setStatus(Request $request)
    {
        if ($deny = $this->denyUnlessAllowed($request)) {
            return $deny;
        }

        $data = $request->validate([
            'binding_id'         => 'required|integer',
            'is_active'          => 'required|boolean',
            'terminate_sessions' => 'nullable|boolean',
        ]);

        $row = DB::table('user_terminal_bindings')->where('id', $data['binding_id'])->first();
        if (!$row) {
            return response()->json(['message' => 'Binding not found.', 'code' => 'BINDING_NOT_FOUND'], 404);
        }

        $active    = (bool) $data['is_active'];
        $terminate = (bool) ($data['terminate_sessions'] ?? true);
        $actorId   = (int) $request->user()->id;

        try {
            DB::table('user_terminal_bindings')
                ->where('id', $row->id)
                ->update([
                    'is_active'  => $active ? 1 : 0,
                    'updated_at' => $this->nowStr(),
                ]);
        } catch (\Throwable $e) {
            Log::error('[TerminalBinding] setStatus failed', ['binding_id' => $row->id, 'error' => $e->getMessage()]);
            return response()->json(['message' => 'Could not update binding.', 'code' => 'UPDATE_FAILED'], 500);
        }

        $sessions = ['closed' => 0, 'skipped_current' => false];
        if (!$active && $terminate) {
            $sessions = $this->terminateSessions($request, (int) $row->user_id, [$row->terminal_fingerprint], $actorId);
        }

        $activeLeft = (int) DB::table('user_terminal_bindings')
            ->where('user_id', $row->user_id)
            ->where('is_active', 1)
            ->count();

        Log::info('[TerminalBinding] status changed', [
            'actor_id'        => $actorId,
            'user_id'         => (int) $row->user_id,
            'binding_id'      => (int) $row->id,
            'fingerprint'     => $row->terminal_fingerprint,
            'is_active'       => $active,
            'active_left'     => $activeLeft,
            'sessions_closed' => $sessions['closed'],
        ]);

        return response()->json([
            'status'                  => true,
            'message'                 => $active ? 'Machine allowed.' : 'Machine not allowed.',
            'binding_id'              => (int) $row->id,
            'is_active'               => $active,
            'active_left'             => $activeLeft, // 0 => user ab kisi bhi machine se login nahi kar payega
            'sessions_closed'         => $sessions['closed'],
            'skipped_current_session' => $sessions['skipped_current'],
        ]);
    }

    // ── POST /terminal-binding/trust-current ──────────────────────────────
    // Body: label (optional)
    // Fingerprint is read server-side from the caller's own session
    // (user_sessions row for this user + X-Device-UID), not from the request body.
    public function trustCurrent(Request $request)
    {
        if ($deny = $this->denyUnlessAllowed($request)) {
            return $deny;
        }

        $data = $request->validate([
            'label' => 'nullable|string|max:100',
        ]);

        $user      = $request->user();
        $deviceUid = trim((string) $request->header('X-Device-UID', ''));

        if ($deviceUid === '') {
            return response()->json([
                'message' => 'X-Device-UID header missing.',
                'code'    => 'DEVICE_UID_MISSING',
            ], 422);
        }

        $session = DB::table('user_sessions')
            ->where('user_id', $user->id)
            ->where('device_uid', $deviceUid)
            ->first();

        $fp = $this->normalizeFingerprint($session->terminal_fingerprint ?? null);
        if ($fp === '') {
            return response()->json([
                'message' => 'No terminal fingerprint found for your current login. Please logout, start the Print Service and login again.',
                'code'    => 'FINGERPRINT_MISSING',
            ], 422);
        }

        $label = $data['label'] ?? ('Trusted by ' . ($user->user_uid ?? $user->id));
        $now   = $this->nowStr();

        try {
            $existing = DB::table('trusted_terminals')->where('terminal_fingerprint', $fp)->first();

            if ($existing) {
                DB::table('trusted_terminals')
                    ->where('id', $existing->id)
                    ->update(['is_active' => 1, 'label' => $label, 'updated_at' => $now]);
            } else {
                DB::table('trusted_terminals')->insert([
                    'terminal_fingerprint' => $fp,
                    'label'                => $label,
                    'is_active'            => 1,
                    'created_at'           => $now,
                    'updated_at'           => $now,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('[TerminalBinding] trust-current failed', ['error' => $e->getMessage()]);
            return response()->json([
                'message' => 'Could not save trusted terminal. Please try again.',
                'code'    => 'TRUST_FAILED',
            ], 500);
        }

        Log::info('[TerminalBinding] terminal trusted', [
            'actor_id'    => $user->id,
            'fingerprint' => $fp,
            'label'       => $label,
        ]);

        return response()->json([
            'status'               => true,
            'message'              => 'This terminal is now trusted.',
            'terminal_fingerprint' => $fp,
        ]);
    }
}