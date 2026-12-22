<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use OTPHP\TOTP;

class PosOtpController extends Controller
{
    public function policy(Request $request)
    {
        $request->validate([
            'action_code' => ['required', 'string', 'max:50'],
            'branch_code' => ['required', 'integer'],
        ]);

        $action = strtoupper(trim((string) $request->action_code));
        $branchCode = (int) $request->branch_code;

        $branchPolicy = DB::table('otp_policies')
            ->where('scope_type', 'BRANCH')
            ->where('scope_id', $branchCode)
            ->where('action_code', $action)
            ->first();

        if ($branchPolicy) {
            return response()->json([
                'required'         => (bool) $branchPolicy->is_required,
                'cooldown_seconds' => $branchPolicy->cooldown_seconds,
                'scope'            => 'BRANCH',
            ]);
        }

        $globalPolicy = DB::table('otp_policies')
            ->where('scope_type', 'GLOBAL')
            ->whereNull('scope_id')
            ->where('action_code', $action)
            ->first();

        return response()->json([
            'required'         => (bool) ($globalPolicy->is_required ?? false),
            'cooldown_seconds' => $globalPolicy->cooldown_seconds ?? null,
            'scope'            => 'GLOBAL',
        ]);
    }

    /**
     * POST /api/pos/totp/setup
     */
    public function setup(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'force' => ['nullable', 'boolean'],
        ]);

        $force = (bool) $request->boolean('force', false);

        $existing = DB::table('user_totp_secrets')
            ->where('user_id', $user->id)
            ->first();

        if ($existing && (int) $existing->is_enabled === 1 && !$force) {
            return response()->json([
                'success' => true,
                'already_enabled' => true,
                'message' => 'TOTP is already enabled for this user.',
            ]);
        }

        $secret = TOTP::create()->getSecret();

        $issuer  = 'Market99 POS';
        $account = $user->email ?: ('user' . $user->id);

        $totp = TOTP::create($secret);
        $totp->setLabel($account);
        $totp->setIssuer($issuer);
        $totp->setDigits(6);
        $totp->setPeriod(30);

        $uri = $totp->getProvisioningUri();

        if ($existing) {
            DB::table('user_totp_secrets')
                ->where('user_id', $user->id)
                ->update([
                    'secret_enc'   => Crypt::encryptString($secret),
                    'is_enabled'   => 0,
                    'confirmed_at' => null,
                    'updated_at'   => now(),
                ]);
        } else {
            DB::table('user_totp_secrets')->insert([
                'user_id'       => $user->id,
                'secret_enc'    => Crypt::encryptString($secret),
                'is_enabled'    => 0,
                'confirmed_at'  => null,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        }

        return response()->json([
            'success' => true,
            'already_enabled' => false,
            'qr_uri'  => $uri,
            'secret'  => $secret,
            'label'   => $account,
            'message' => 'Scan QR in Google Authenticator and then confirm OTP once.',
        ]);
    }

    /**
     * POST /api/pos/totp/confirm
     * body: { code: "123456" }
     */
    public function confirm(Request $request)
    {
        $request->validate([
            'code' => ['required', 'string', 'min:6', 'max:8'],
        ]);

        $user = $request->user();

        $row = DB::table('user_totp_secrets')
            ->where('user_id', $user->id)
            ->first();

        if (!$row) {
            return response()->json([
                'success' => false,
                'message' => 'TOTP not setup',
            ], 422);
        }

        $secret = Crypt::decryptString($row->secret_enc);

        $totp = TOTP::create($secret);
        $totp->setDigits(6);
        $totp->setPeriod(30);

        $ok = $totp->verify(trim((string) $request->code), null, 1);

        if (!$ok) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid code',
            ], 422);
        }

        DB::table('user_totp_secrets')
            ->where('user_id', $user->id)
            ->update([
                'is_enabled'   => 1,
                'confirmed_at' => now(),
                'last_used_at' => now(),
                'updated_at'   => now(),
            ]);

        return response()->json([
            'success' => true,
            'message' => 'TOTP enabled',
        ]);
    }

    /**
     * POST /api/pos/totp/verify
     * body: { branch_code, action_code, code, ref_id?, meta? }
     */
    public function verify(Request $request)
    {
        $request->validate([
            'branch_code' => ['required', 'integer'],
            'action_code' => ['required', 'string', 'max:50'],
            'code'        => ['required', 'string', 'min:6', 'max:8'],
            'ref_id'      => ['nullable', 'string', 'max:80'],
            'meta'        => ['nullable', 'array'],
        ]);

        $cashier = $request->user();
        $branchCode = (int) $request->branch_code;
        $action = strtoupper(trim((string) $request->action_code));
        $code = trim((string) $request->code);

        $approvers = DB::table('branch_otp_approvers as a')
            ->join('users as u', 'u.id', '=', 'a.approver_user_id')
            ->leftJoin('user_totp_secrets as s', 's.user_id', '=', 'u.id')
            ->where('a.branch_code', $branchCode)
            ->where('a.is_active', 1)
            ->orderBy('a.priority')
            ->select(
                'a.approver_user_id',
                'a.priority',
                'u.name as approver_name',
                's.secret_enc',
                's.is_enabled'
            )
            ->get();

        if ($approvers->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'No OTP approver configured for this branch',
            ], 422);
        }

        $matched = null;

        foreach ($approvers as $ap) {
            if (!(int) ($ap->is_enabled ?? 0)) {
                continue;
            }

            if (empty($ap->secret_enc)) {
                continue;
            }

            $secret = Crypt::decryptString($ap->secret_enc);

            $totp = TOTP::create($secret);
            $totp->setDigits(6);
            $totp->setPeriod(30);

            if ($totp->verify($code, null, 1)) {
                $matched = $ap;

                DB::table('user_totp_secrets')
                    ->where('user_id', $ap->approver_user_id)
                    ->update([
                        'last_used_at' => now(),
                        'updated_at'   => now(),
                    ]);

                break;
            }
        }

        if (!$matched) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid OTP',
            ], 422);
        }

        DB::table('otp_events')->insert([
            'branch_code'         => $branchCode,
            'action_code'         => $action,
            'cashier_user_id'     => $cashier->id,
            'approved_by_user_id' => $matched->approver_user_id,
            'priority_used'       => $matched->priority,
            'device_uid'          => $request->header('X-Device-UID'),
            'ref_id'              => $request->ref_id ?? null,
            'meta'                => $request->meta ? json_encode($request->meta) : null,
            'approved_at'         => now(),
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);

        return response()->json([
            'success' => true,
            'approved_by' => [
                'user_id'  => $matched->approver_user_id,
                'name'     => $matched->approver_name,
                'priority' => $matched->priority,
            ],
        ]);
    }
}
