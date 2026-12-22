<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use App\Models\User;
use Carbon\Carbon;
use App\Http\Controllers\Api\BillComparisonController;
class AuthController extends Controller
{
    // ── Rate Limit Config ─────────────────────────────────────────────────
    const MAX_ATTEMPTS    = 5;
    const LOCKOUT_SECONDS = 180;
    const OTP_CACHE_TTL   = 300;

    // ── Rate Limit Cache Key ──────────────────────────────────────────────
    private function rateLimitKey(string $identifier, string $ip): string
    {
        return "login_attempts:" . md5($identifier . $ip);
    }

    // ── OTP Policy Cache Key ──────────────────────────────────────────────
    private function otpPolicyCacheKey(?int $branchCode): string
    {
        return "otp_policies:" . ($branchCode ?? 'global');
    }

    private function nowStr(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    public function login(Request $request)
    {
        $request->validate([
            'user_uid'        => 'required|string',
            'password'        => 'required',
            'device_uid'      => 'required|string',
            'fy_code'         => 'required|string',
            'force_terminate' => 'nullable|boolean',
			'terminal_fingerprint' => 'nullable|string',
        ]);

        /* =====================================================
           RATE LIMITING — File Cache compatible
           5 failed attempts → 5 min lockout
        ===================================================== */
        $rateLimitKey = $this->rateLimitKey($request->user_uid, $request->ip());
        $attempts     = (int) Cache::get($rateLimitKey, 0);

        // if ($attempts >= self::MAX_ATTEMPTS) {
        //     // ✅ FIX: Redis connection() hataya, file cache compatible TTL
        //     $lockedAt = Cache::get($rateLimitKey . '_locked_at', time());
        //     $elapsed  = time() - $lockedAt;
        //     $ttl      = max(0, self::LOCKOUT_SECONDS - $elapsed);

        //     return response()->json([
        //         'message'     => 'Too many failed login attempts. Please try again later.',
        //         'retry_after' => $ttl . ' seconds',
        //         'code'        => 'RATE_LIMITED',
        //     ], 429);
        // }

        /* =====================================================
           CREDENTIALS CHECK
        ===================================================== */
        $userRecord = User::where('user_uid', trim($request->user_uid))->first();

        
        if (!$userRecord || !\Illuminate\Support\Facades\Hash::check($request->password, $userRecord->password)) {

            // FIX: pehle failed attempt pe locked_at store karo
            if ($attempts === 0) {
                Cache::put($rateLimitKey . '_locked_at', time(), self::LOCKOUT_SECONDS);
            }
            Cache::put($rateLimitKey, $attempts + 1, self::LOCKOUT_SECONDS);

            $remaining = self::MAX_ATTEMPTS - ($attempts + 1);

            return response()->json([
                'message'            => 'Invalid credentials',
                'attempts_remaining' => max(0, $remaining),
            ], 401);
        }
        /* =====================================================
           LOGIN CLIENT (desktop app vs web) — fail-open
        ===================================================== */
        $clientBlock = $this->checkLoginClient($userRecord, $request);
        if ($clientBlock) {
            return response()->json([
                'message' => $clientBlock['message'],
                'code'    => $clientBlock['code'],
            ], 403);
        }
        Auth::login($userRecord);

        // ── Login successful → clear rate limit ───────────────────────────
        Cache::forget($rateLimitKey);
        Cache::forget($rateLimitKey . '_locked_at');

        /* =====================================================
           LOAD USER (with relations)
        ===================================================== */
        $user = User::with([
            'role',
            'activeBranchRole.branch',
            'activeBranchRole.role',
        ])->find(Auth::id());

        $mapping     = $user?->activeBranchRole;
        $userRole    = optional($user->role)->name;
        $posRoleName = optional(optional($mapping)->role)->name;

        $deviceUid = trim((string) $request->device_uid);
        $force     = (bool) $request->boolean('force_terminate', false);

        $canForce       = $this->canForceTerminate($user->id, $user->role_id);
        $canMultiDevice = $this->canMultiDeviceLogin($user->id, $user->role_id);

        /* =====================================================
           FIN YEAR VALIDATION
           MSSQL FIX: where() chaining is fine, no change needed.
        ===================================================== */
        $fyCode = trim((string) $request->fy_code);

        $fyRow = DB::table('mst_fin_year')
            ->where('fy_code', $fyCode)
            ->where('is_active', 1)
            ->first();

        if (!$fyRow) {
            return response()->json([
                'message' => 'Invalid Financial Year selected'
            ], 422);
        }

        $finYear = trim($fyRow->label ?? '');
        $finYear = preg_replace('/^FY\s*/i', '', $finYear);

        /* =====================================================
           TIME (IST)
        ===================================================== */
        $currentLoginAt    = Carbon::now('Asia/Kolkata');
        $currentLoginAtStr = $currentLoginAt->format('Y-m-d H:i:s');


        /* =====================================================
           TERMINAL BINDING (fail-open, flag + mode controlled)
        ===================================================== */
        $bindBranchCode = $mapping ? optional($mapping->branch)->branch_code : null;

        $terminalBlock = $this->checkTerminalBinding(
            $user,
            $request->terminal_fingerprint,
            $deviceUid,
            $bindBranchCode,
            $request->ip()
        );

        if ($terminalBlock) {
            return response()->json([
                'message' => $terminalBlock['message'],
                'code'    => $terminalBlock['code'],
            ], 403);
        }

        /* =====================================================
           POS CONTEXT
        ===================================================== */
        $branchCode   = null;
        $terminalCode = null;

        if ($mapping) {
            $branchCode = optional($mapping->branch)->branch_code;

            if ($branchCode !== null && $branchCode !== '') {
                $branchCode   = (int) $branchCode;
                $terminalCode = $this->resolveTerminal((string) $branchCode, $deviceUid, $user->id);
            }
        }

        /* =====================================================
           DAY END RESTRICTION (CASHIER ONLY)
           Agar cashier ne aaj (IST) day-end close kar diya,
           to usi date me dubara login block.
        ===================================================== */
        $userRoleName = optional($user->role)->name;
        if ($userRoleName === 'Cashier' || $userRoleName === 'cashier') {
            if ($branchCode !== null && $branchCode !== '' && $terminalCode) {
                $today = Carbon::now('Asia/Kolkata')->toDateString();

                $dayEnded = DB::table('shifts')
                    ->where('user_id', $user->id)
                    ->where('status', 'closed')
                    ->whereDate('closed_at', $today)
                    ->whereDate('opened_at', $today)
                    ->where('branch_code', (int) $branchCode)
                    ->where('terminal_code', $terminalCode)
                    ->exists();

                if ($dayEnded) {
                    return response()->json([
                        'message' => "You have already closed your shift for $today. You cannot login again today.",
                        'code'    => 'DAY_END_DONE',
                    ], 403);
                }
            }
        }

        /* =====================================================
           GLOBAL DEVICE LOCK
        ===================================================== */
        $activeGlobal = DB::table('user_sessions')
            ->where('user_id', $user->id)
            ->where('active', 1)
            ->first();

        if ($activeGlobal && (string) $activeGlobal->device_uid !== (string) $deviceUid) {

            if ($canMultiDevice) {
                // Multi-device allowed

            } elseif ($force && $canForce) {
                DB::table('user_sessions')
                    ->where('id', $activeGlobal->id)
                    ->update([
                        'active'                => 0,
                        'terminated_by_user_id' => $user->id,
                        'terminated_at'         => $this->nowStr(),
                        'updated_at'            => $this->nowStr(),
                    ]);
            } else {
                $posActive = DB::table('pos_user_sessions')
                    ->where('user_id', $user->id)
                    ->where('active', 1)
                    ->orderByDesc('id')
                    ->first();

                $attempted = [
                    'branch_code'   => $posActive->branch_code ?? $branchCode ?? null,
                    'terminal_code' => null,
                    'device_uid'    => $deviceUid,
                    'last_seen_at'  => $currentLoginAtStr,
                ];

                if ($attempted['branch_code']) {
                    $attempted['terminal_code'] = $this->resolveTerminal(
                        (string) $attempted['branch_code'],
                        $deviceUid,
                        $user->id
                    );
                }

                return response()->json([
                    'message'             => 'You are already logged in on another device. Please terminate previous session to continue.',
                    'code'                => 'DEVICE_LOCKED',
                    'can_force_terminate' => $canForce,
                    'active_session'      => [
                        'session_id'    => $activeGlobal->id,
                        'device_uid'    => $activeGlobal->device_uid,
                        'last_seen_at'  => $activeGlobal->last_seen_at,
                        'created_at'    => $activeGlobal->created_at,
                        'branch_code'   => $posActive->branch_code ?? null,
                        'terminal_code' => $posActive->terminal_code ?? null,
                    ],
                    'attempted_login' => $attempted,
                ], 409);
            }
        }

        $sessionKey = bin2hex(random_bytes(32));
        $nowStr     = $this->nowStr();

        $existingSession = DB::table('user_sessions')
            ->where('user_id', $user->id)
            ->where('device_uid', $deviceUid)
            ->first();

        if ($existingSession) {
            DB::table('user_sessions')
                ->where('id', $existingSession->id)
                ->update([
                    'session_key'           => $sessionKey,
                    'active'                => 1,
                    'last_seen_at'          => $nowStr,
					'terminal_fingerprint'  => $request->terminal_fingerprint ?? null,
                    'terminated_by_user_id' => null,
                    'terminated_at'         => null,
                    'updated_at'            => $nowStr,
                ]);
        } else {
            DB::table('user_sessions')->insert([
                'user_id'               => $user->id,
                'device_uid'            => $deviceUid,
                'session_key'           => $sessionKey,
                'active'                => 1,
                'last_seen_at'          => $nowStr,
				'terminal_fingerprint' => $request->terminal_fingerprint ?? null,
                'terminated_by_user_id' => null,
                'terminated_at'         => null,
                'created_at'            => $nowStr,
                'updated_at'            => $nowStr,
            ]);
        }

        /* =====================================================
           POS SESSION TRACKING
        ===================================================== */
        $lastLoginAtStr = null;

        if ($mapping && $branchCode) {
            $rawLast = DB::table('pos_user_sessions')
                ->where('user_id', $user->id)
                ->where('branch_code', $branchCode)
                ->orderByDesc('id')
                ->value('last_seen_at');

            if ($rawLast) {
                $lastLoginAtStr = Carbon::parse($rawLast, 'UTC')
                    ->setTimezone('Asia/Kolkata')
                    ->format('Y-m-d H:i:s');
            }

            $activePos = DB::table('pos_user_sessions')
                ->where('user_id', $user->id)
                ->where('branch_code', $branchCode)
                ->where('active', 1)
                ->first();

            if ($activePos) {
                if ((string) $activePos->device_uid === (string) $deviceUid) {
                    DB::table('pos_user_sessions')
                        ->where('id', $activePos->id)
                        ->update([
                            'terminal_code' => $terminalCode,
                            'fy_code'       => $fyCode,
                            'fin_year'      => $finYear,
                            'last_seen_at'  => $currentLoginAtStr,
                            'updated_at'    => $currentLoginAtStr,
                        ]);
                } elseif ($canMultiDevice) {
                    // Multi-device allowed

                } elseif ($force && $canForce) {
                    DB::table('pos_user_sessions')
                        ->where('id', $activePos->id)
                        ->update([
                            'active'                        => 0,
                            'terminated_by_user_id'         => $user->id,
                            'terminated_at'                 => $currentLoginAtStr,
                            'terminated_from_terminal_code' => $terminalCode,
                            'updated_at'                    => $currentLoginAtStr,
                        ]);
                } else {
                    return response()->json([
                        'message'             => 'You are already logged in on another terminal. Please terminate previous session to continue.',
                        'code'                => 'TERMINAL_LOCKED',
                        'can_force_terminate' => $canForce,
                        'active_session'      => [
                            'session_id'    => $activePos->id,
                            'branch_code'   => $activePos->branch_code,
                            'terminal_code' => $activePos->terminal_code,
                            'device_uid'    => $activePos->device_uid,
                            'last_seen_at'  => $activePos->last_seen_at,
                            'created_at'    => $activePos->created_at,
                        ],
                        'attempted_login' => [
                            'branch_code'   => $branchCode,
                            'terminal_code' => $terminalCode,
                            'device_uid'    => $deviceUid,
                            'last_seen_at'  => $currentLoginAtStr,
                        ],
                    ], 409);
                }
            }

            $existingPos = DB::table('pos_user_sessions')
                ->where('user_id', $user->id)
                ->where('branch_code', $branchCode)
                ->where('device_uid', $deviceUid)
                ->first();

            if ($existingPos) {
                DB::table('pos_user_sessions')
                    ->where('id', $existingPos->id)
                    ->update([
                        'terminal_code'                 => $terminalCode,
                        'fin_year'                      => $finYear,
                        'fy_code'                       => $fyCode,
                        'active'                        => 1,
                        'last_seen_at'                  => $currentLoginAtStr,
                        'terminated_by_user_id'         => null,
                        'terminated_at'                 => null,
                        'terminated_from_terminal_code' => null,
                        'updated_at'                    => $currentLoginAtStr,
                    ]);
            } else {
                DB::table('pos_user_sessions')->insert([
                    'user_id'       => $user->id,
                    'branch_code'   => $branchCode,
                    'terminal_code' => $terminalCode,
                    'device_uid'    => $deviceUid,
                    'fin_year'      => $finYear,
                    'fy_code'       => $fyCode,
                    'active'        => 1,
                    'last_seen_at'  => $currentLoginAtStr,
                    'created_at'    => $currentLoginAtStr,
                    'updated_at'    => $currentLoginAtStr,
                ]);
            }
        }

        /* =====================================================
           OTP POLICIES — Cache
        ===================================================== */
        $otpCacheKey = $this->otpPolicyCacheKey($branchCode);
        $otpPolicies = Cache::remember($otpCacheKey, self::OTP_CACHE_TTL, function () use ($branchCode) {
            return $this->getRequiredOtpPolicies($branchCode);
        });
        $otpRequired = !empty($otpPolicies);

        $invoiceSeriesInfo = [];

        if ($branchCode !== null && $branchCode !== '' && $terminalCode) {
            $docTypesToReconcile = ['1', '2', '3']; // Sale Bill, B2B, Sale Return

            $billComparisonController = new BillComparisonController();

            foreach ($docTypesToReconcile as $docType) {
                try {
                    $reconcileRequest = new Request([
                        'branch_code'   => (string) $branchCode,
                        'terminal_code' => $terminalCode,
                        'fy_code'       => $fyCode,
                        'doc_type'      => $docType,
                    ]);

                    $reconcileResponse = json_decode(
                        $billComparisonController->reconcileInvoiceSeries($reconcileRequest)->getContent(),
                        true
                    );

                    if ($reconcileResponse['success'] ?? false) {
                        $invoiceSeriesInfo[$docType] = $reconcileResponse['data'];
                    } else {
                        // ── NAYA: pehle ye silently skip ho raha tha, ab log hoga ──
                        \Illuminate\Support\Facades\Log::warning('[Login] Invoice series reconcile returned success=false', [
                            'branch_code'   => $branchCode,
                            'terminal_code' => $terminalCode,
                            'doc_type'      => $docType,
                            'response'      => $reconcileResponse, // pura response — error_type + message dikhega
                        ]);
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('[Login] Invoice series reconcile failed', [
                        'branch_code'   => $branchCode,
                        'terminal_code' => $terminalCode,
                        'doc_type'      => $docType,
                        'error'         => $e->getMessage(),
                    ]);
                }
            }
        }
        /* =====================================================
           TOKEN
        ===================================================== */
        $token = $user->createToken('pos-token')->plainTextToken;

        return response()->json([
            'token'         => $token,
            'terminal_code' => $terminalCode,
            'ofline_terminal' => $this->mirrorAlpha($terminalCode),
            'fin_year'      => $finYear,
            'fy_code'       => $fyCode,

            'current_login_at' => $currentLoginAtStr,
            'last_login_at'    => $lastLoginAtStr,

            'otp_required' => $otpRequired,
            'otp_policies' => $otpPolicies,
            'invoice_series' => $invoiceSeriesInfo,
            'user' => [
                'id'       => $user->id,
                'user_uid' => $user->user_uid,
                'name'     => $user->name,
                'email'    => $user->email,

                'current_login_at' => $currentLoginAtStr,
                'last_login_at'    => $lastLoginAtStr,
                'default_dashboard_route' => $user->default_dashboard_route,   // ← NEW (per-user override)

                'role' => [
                    'id'   => $user->role_id,
                    'name' => $userRole,
                    'default_dashboard_route' => optional($user->role)->default_dashboard_route,   // ← NEW (role-level)
                ],

                'pos_role' => $mapping ? [
                    'id'   => optional($mapping->role)->id,
                    'name' => $posRoleName,
                ] : null,

                'branch' => $mapping ? [
                    'id'          => optional($mapping->branch)->id,
                    'branch_code' => optional($mapping->branch)->branch_code,
                    'branch_name' => optional($mapping->branch)->branch_name,
                    'accnt_name'  => optional($mapping->branch)->accnt_name,
                ] : null,

                'fy' => [
                    'fin_year' => $finYear,
                    'fy_code'  => $fyCode,
                ],
            ],
        ]);
    }

    /**
     * GLOBAL heartbeat
     */
    public function ping(Request $request)
    {
        $user      = $request->user();
        $deviceUid = trim((string) ($request->header('X-Device-UID') ?? ''));

        $row = DB::table('user_sessions')
            ->where('user_id', $user->id)
            ->where('device_uid', $deviceUid)
            ->first();

        if (!$row || (int) $row->active !== 1) {
            $lastTerm = DB::table('user_sessions')
                ->where('user_id', $user->id)
                ->whereNotNull('terminated_at')
                ->orderByDesc('terminated_at')
                ->first();

            $byUserName = null;
            if ($lastTerm?->terminated_by_user_id) {
                $byUserName = DB::table('users')
                    ->where('id', $lastTerm->terminated_by_user_id)
                    ->value('name');
            }

            $posTerm = DB::table('pos_user_sessions')
                ->where('user_id', $user->id)
                ->whereNotNull('terminated_at')
                ->orderByDesc('terminated_at')
                ->first();

            return response()->json([
                'code'       => 'SESSION_TERMINATED',
                'message'    => 'Your session has been terminated. Please login again.',
                'terminated' => [
                    'by_user_id'    => $lastTerm->terminated_by_user_id ?? null,
                    'by_user_name'  => $byUserName,
                    'at'            => $lastTerm->terminated_at ?? null,
                    'from_terminal' => $posTerm->terminated_from_terminal_code ?? null,
                    'branch_code'   => $posTerm->branch_code ?? null,
                ],
            ], 401);
        }

        $nowStr = $this->nowStr();
        DB::table('user_sessions')
            ->where('id', $row->id)
            ->update(['last_seen_at' => $nowStr, 'updated_at' => $nowStr]);

        return response()->json(['ok' => true]);
    }
    public function refreshToken(Request $request)
    {
        $user = $request->user();
        $newToken = $user->createToken('pos-token')->plainTextToken;

        // Purana token turant delete NAHI karna — jo bhi request usi waqt purane
        // token se already chal rahi thi (ping, ya koi aur call), wo safely
        // complete ho jaaye. Purana token apni khud ki 8-hour expiry se hi
        // naturally invalid ho jaayega — koi race condition nahi banti.
        return response()->json(['token' => $newToken]);
    }
    /**
     * Logout
     */
    public function logout(Request $request)
    {
        $user      = $request->user();
        $deviceUid = $request->header('X-Device-UID') ?? $request->device_uid;

        if ($user && $deviceUid) {
            $nowStr = $this->nowStr();

            DB::table('user_sessions')
                ->where('user_id', $user->id)
                ->where('device_uid', $deviceUid)
                ->update([
                    'active'                => 0,
                    'terminated_at'         => $nowStr,
                    'terminated_by_user_id' => $user->id,
                    'updated_at'            => $nowStr,
                ]);

            DB::table('pos_user_sessions')
                ->where('user_id', $user->id)
                ->where('device_uid', $deviceUid)
                ->update(['active' => 0, 'updated_at' => $nowStr]);

            $request->user()->currentAccessToken()?->delete();

            $branchCode = DB::table('pos_user_sessions')
                ->where('user_id', $user->id)
                ->where('device_uid', $deviceUid)
                ->value('branch_code');

            Cache::forget($this->otpPolicyCacheKey($branchCode));
        }

        return response()->json(['message' => 'Logged out successfully']);
    }

    /**
     * Clear cache
     */
    public function clearCache(Request $request)
    {
        $user = $request->user();

        try {
            if ($user?->id) {
                Cache::forget("allowed_routes_{$user->id}");
                Cache::forget("menus_for_user_{$user->id}");
                Cache::forget("permissions_for_user_{$user->id}");
                Cache::forget($this->otpPolicyCacheKey(null));
            }

            Cache::forget("menus_tree");
            Cache::forget("menus_all");

            return response()->json(['status' => true, 'message' => 'Backend cache cleared']);

        } catch (\Throwable $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Backend cache clear failed',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    private function canMultiDeviceLogin(int $userId, ?int $roleId): bool
    {
        $userSetting = DB::table('user_device_lock_settings')
            ->where('user_id', $userId)
            ->whereNull('role_id')
            ->first();

        if ($userSetting !== null) {
            return (bool) $userSetting->allow_multi_device;
        }

        if ($roleId) {
            $roleSetting = DB::table('user_device_lock_settings')
                ->whereNull('user_id')
                ->where('role_id', $roleId)
                ->first();

            if ($roleSetting !== null) {
                return (bool) $roleSetting->allow_multi_device;
            }
        }

        $global = DB::table('user_device_lock_settings')
            ->whereNull('user_id')
            ->whereNull('role_id')
            ->first();

        return $global ? (bool) $global->allow_multi_device : false;
    }

    private function canForceTerminate(int $userId, ?int $roleId): bool
    {
        $userSetting = DB::table('user_device_lock_settings')
            ->where('user_id', $userId)
            ->whereNull('role_id')
            ->first();

        if ($userSetting !== null) {
            return (bool) $userSetting->can_force_terminate;
        }

        if ($roleId) {
            $roleSetting = DB::table('user_device_lock_settings')
                ->whereNull('user_id')
                ->where('role_id', $roleId)
                ->first();

            if ($roleSetting !== null) {
                return (bool) $roleSetting->can_force_terminate;
            }
        }

        $global = DB::table('user_device_lock_settings')
            ->whereNull('user_id')
            ->whereNull('role_id')
            ->first();

        return $global ? (bool) $global->can_force_terminate : false;
    }

    private function getRequiredOtpPolicies(?int $branchCode = null): array
    {
        $actionCodes = DB::table('otp_policies')
            ->select('action_code')
            ->distinct()
            ->pluck('action_code')
            ->map(fn($code) => strtoupper(trim((string) $code)))
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        $result = [];

        foreach ($actionCodes as $actionCode) {
            $policy = $this->getEffectiveOtpPolicy($actionCode, $branchCode);

            if ($policy && (int) $policy->is_required === 1) {
                $result[] = [
                    'id'               => $policy->id ?? null,
                    'scope_type'       => $policy->scope_type ?? null,
                    'scope_id'         => $policy->scope_id ?? null,
                    'action_code'      => $actionCode,
                    'is_required'      => true,
                    'cooldown_seconds' => $policy->cooldown_seconds ?? null,
                ];
            }
        }

        return $result;
    }

    private function getEffectiveOtpPolicy(string $actionCode, ?int $branchCode = null): ?object
    {
        $actionCode = strtoupper(trim($actionCode));
        if ($actionCode === '') return null;

        if ($branchCode) {
            $branchPolicy = DB::table('otp_policies')
                ->where('scope_type', 'BRANCH')
                ->where('scope_id', $branchCode)
                ->where('action_code', $actionCode)
                ->orderByDesc('id')
                ->first();

            if ($branchPolicy) return $branchPolicy;
        }

        return DB::table('otp_policies')
            ->where('scope_type', 'GLOBAL')
            ->where('action_code', $actionCode)
            ->orderByDesc('id')
            ->first();
    }
    // ── Login client (desktop app vs web) ─────────────────────────────────
    // Desktop app sends X-Client-Type: desktop + X-Client-Key: <secret from .env>.
    // Anything else is treated as web.
    private function detectLoginClient(Request $request): string
    {
        $secret = (string) config('app.desktop_client_key', '');
        $sent   = (string) $request->header('X-Client-Key', '');
        $type   = strtolower(trim((string) $request->header('X-Client-Type', '')));

        if ($secret !== '' && $type === 'desktop' && hash_equals($secret, $sent)) {
            return 'desktop';
        }
        return 'web';
    }

    /**
     * Returns null if allowed, or ['code' => ..., 'message' => ...] if blocked.
     * Fail-open: no setting / no column / no secret configured -> allowed.
     */
    private function checkLoginClient($user, Request $request): ?array
    {
        try {
            $allowed = strtolower(trim((string) ($user->login_client ?? 'any')));
            if ($allowed === '' || $allowed === 'any') {
                return null;
            }

            // Without a configured secret we cannot tell desktop from web
            if ((string) config('app.desktop_client_key', '') === '') {
                \Illuminate\Support\Facades\Log::warning('[Login] DESKTOP_CLIENT_KEY not set, login_client check skipped', [
                    'user_id' => $user->id ?? null,
                ]);
                return null;
            }

            $client = $this->detectLoginClient($request);
            if ($client === $allowed) {
                return null;
            }

            \Illuminate\Support\Facades\Log::warning('[Login] client not allowed for user', [
                'user_id' => $user->id ?? null,
                'allowed' => $allowed,
                'client'  => $client,
                'ip'      => $request->ip(),
            ]);

            return [
                'code'    => 'CLIENT_NOT_ALLOWED',
                'message' => $allowed === 'desktop'
                    ? 'This user can log in only from the POS desktop application.'
                    : 'This user cannot log in from the POS desktop application.',
            ];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Login] client check failed (fail-open)', ['error' => $e->getMessage()]);
            return null;
        }
    }
        // ── Terminal Binding ──────────────────────────────────────────────────
    private function normalizeFingerprint(?string $fp): string
    {
        return strtolower(trim((string) $fp));
    }

    private function terminalBindMode(): string
    {
        return config('app.terminal_bind_mode', 'log') === 'enforce' ? 'enforce' : 'log';
    }

    // Same hierarchy as canMultiDeviceLogin: user → role → global
    private function isTerminalBindingEnforced(int $userId, ?int $roleId): bool
    {
        $userSetting = DB::table('user_device_lock_settings')
            ->where('user_id', $userId)
            ->whereNull('role_id')
            ->first();

        if ($userSetting !== null) {
            return (bool) $userSetting->bind_to_terminal;
        }

        if ($roleId) {
            $roleSetting = DB::table('user_device_lock_settings')
                ->whereNull('user_id')
                ->where('role_id', $roleId)
                ->first();

            if ($roleSetting !== null) {
                return (bool) $roleSetting->bind_to_terminal;
            }
        }

        $global = DB::table('user_device_lock_settings')
            ->whereNull('user_id')
            ->whereNull('role_id')
            ->first();

        return $global ? (bool) $global->bind_to_terminal : false;
    }

    private function logTerminalAttempt(int $userId, ?string $fp, string $deviceUid, $branchCode, ?string $ip, string $reason): void
    {
        try {
            DB::table('terminal_login_attempts')->insert([
                'user_id'              => $userId,
                'terminal_fingerprint' => $fp !== '' ? $fp : null,
                'device_uid'           => $deviceUid,
                'branch_code'          => ($branchCode !== null && $branchCode !== '') ? (int) $branchCode : null,
                'ip_address'           => $ip,
                'reason'               => $reason,
                'created_at'           => $this->nowStr(),
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Login] terminal attempt log failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Returns null if login is allowed, or ['code' => ..., 'message' => ...] if it must be blocked.
     * FAIL-OPEN: any internal error → log warning and allow login.
     */
    private function checkTerminalBinding($user, ?string $rawFp, string $deviceUid, $branchCode, ?string $ip): ?array
    {
        try {
            // Flag OFF → new tables are not touched at all
            if (!$this->isTerminalBindingEnforced((int) $user->id, $user->role_id ? (int) $user->role_id : null)) {
                return null;
            }

            $enforce = $this->terminalBindMode() === 'enforce';
            $fp      = $this->normalizeFingerprint($rawFp);

            // 1) Fingerprint missing
            if ($fp === '') {
                $this->logTerminalAttempt($user->id, null, $deviceUid, $branchCode, $ip, $enforce ? 'FINGERPRINT_MISSING' : 'LOG_FINGERPRINT_MISSING');
                return $enforce ? [
                    'code'    => 'FINGERPRINT_MISSING',
                    'message' => 'Terminal ID not detected. Please make sure the M99 Service is running and try again.',
                ] : null;
            }

            // 2) Trusted (admin/testing) machine → skip binding completely
            $trusted = DB::table('trusted_terminals')
                ->where('terminal_fingerprint', $fp)
                ->where('is_active', 1)
                ->exists();
            if ($trusted) {
                return null;
            }

            // 3) Existing bindings of this user (active + inactive)
            $rows = DB::table('user_terminal_bindings')
                ->where('user_id', $user->id)
                ->get(['terminal_fingerprint', 'is_active']);

            foreach ($rows as $r) {
                if ((int) $r->is_active === 1 && $this->normalizeFingerprint($r->terminal_fingerprint) === $fp) {
                    return null; // allowed machine
                }
            }

            // 4) First-use auto-bind: only if user has NO binding row at all (not even inactive)
            if ($rows->isEmpty()) {
                if (!$enforce) {
                    $this->logTerminalAttempt($user->id, $fp, $deviceUid, $branchCode, $ip, 'LOG_NO_BINDING');
                    return null;
                }

                try {
                    DB::table('user_terminal_bindings')->insert([
                        'user_id'              => $user->id,
                        'terminal_fingerprint' => $fp,
                        'label'                => 'auto-bind first login',
                        'is_active'            => 1,
                        'bound_by_user_id'     => null,
                        'created_at'           => $this->nowStr(),
                        'updated_at'           => $this->nowStr(),
                    ]);
                    return null;
                } catch (\Throwable $e) {
                    // Race: another request bound it at the same time → re-check
                    $nowBound = DB::table('user_terminal_bindings')
                        ->where('user_id', $user->id)
                        ->where('terminal_fingerprint', $fp)
                        ->where('is_active', 1)
                        ->exists();
                    if ($nowBound) {
                        return null;
                    }
                    throw $e;
                }
            }

            // 5) Bound elsewhere → not allowed
            $this->logTerminalAttempt($user->id, $fp, $deviceUid, $branchCode, $ip, $enforce ? 'TERMINAL_NOT_ALLOWED' : 'LOG_TERMINAL_NOT_ALLOWED');

            return $enforce ? [
                'code'    => 'TERMINAL_NOT_ALLOWED',
                'message' => 'This user is not allowed to log in from this machine. Please contact admin.',
            ] : null;

        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Login] Terminal binding check failed (fail-open)', [
                'user_id' => $user->id ?? null,
                'error'   => $e->getMessage(),
            ]);
            return null;
        }
    }

    private function resolveTerminal(string $branchCode, string $deviceUid, int $userId): string
    {
        $existingUserTerminal = DB::table('pos_terminals')
            ->where('branch_code', $branchCode)
            ->where('user_id', $userId)
            ->first();

        if ($existingUserTerminal) {
            DB::table('pos_terminals')
                ->where('id', $existingUserTerminal->id)
                ->update(['device_uid' => $deviceUid, 'active' => 1, 'updated_at' => $this->nowStr()]);

            return $existingUserTerminal->terminal_code;
        }

        $existingDevice = DB::table('pos_terminals')
            ->where('branch_code', $branchCode)
            ->where('device_uid', $deviceUid)
            ->first();

        if ($existingDevice) return $existingDevice->terminal_code;

        $count        = (int) DB::table('pos_terminals')->where('branch_code', $branchCode)->count();
        $terminalCode = $this->numberToAlpha($count + 1);

        $nowStr = $this->nowStr();
        DB::table('pos_terminals')->insert([
            'branch_code'   => $branchCode,
            'user_id'       => $userId,
            'terminal_code' => $terminalCode,
            'device_uid'    => $deviceUid,
            'active'        => 1,
            'created_at'    => $nowStr,
            'updated_at'    => $nowStr,
        ]);

        return $terminalCode;
    }
    private function mirrorAlpha(?string $str): ?string
    {
        if ($str === null) {
            return null;
        }

        $result = '';
        foreach (str_split($str) as $ch) {
            if (ctype_upper($ch)) {
                $result .= chr(90 - (ord($ch) - 65));  
            } elseif (ctype_lower($ch)) {
                $result .= chr(122 - (ord($ch) - 97)); 
            } else {
                $result .= $ch;
            }
        }

        return $result;
    }
    private function numberToAlpha(int $num): string
    {
        $result = '';
        while ($num > 0) {
            $num--;
            $result = chr(65 + ($num % 26)) . $result;
            $num    = intdiv($num, 26);
        }
        return $result;
    }
}