<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use App\Models\MstEdc;

class MstEdcController extends Controller
{
    private function resolveBranchCode(Request $request): string
    {
        $user = $request->user();
        $mapping = $user->activeBranchRole ?? null;

        if ($mapping && $mapping->branch && $mapping->branch->branch_code) {
            return (string) $mapping->branch->branch_code;
        }

        $branch = $request->query('branch_code') ?? $request->input('branch_code');
        if ($branch) return (string) $branch;

        abort(response()->json(['ok' => false, 'msg' => 'No branch mapping'], 400));
    }

    // Helper: PaytmEcrController jo cache key use karta hai (mst_edc_{mid}_{tid}),
    // wahi yahan bhi clear karte hain taaki DB update ke baad stale row serve na ho.
    private function forgetEdcCache(?string $mid, ?string $tid): void
    {
        if ($mid && $tid) {
            Cache::forget("mst_edc_{$mid}_{$tid}");
        }
    }

    public function index(Request $request)
    {
        $branchCode = $this->resolveBranchCode($request);

        $rows = MstEdc::where('branch_code', $branchCode)
            ->orderByDesc('is_active')
            ->orderByDesc('id')
            ->get();

        // Abhi encrypt/decrypt nahi kar rahe — jo bhi DB me hai wahi as-is bhejo.
        // TODO: 5-10 store pe testing hone ke baad merchant_key ko secure (encrypt/decrypt) karenge.
        // merchant_key ab model me hidden nahi hai, isliye seedha JSON me chala jaayega.

        // Counter (terminal_code) -> user: pos_terminals mein har counter ka user login par bana hota hai.
        $terminals = DB::table('pos_terminals as t')
            ->leftJoin('users as u', 'u.id', '=', 't.user_id')
            ->where('t.branch_code', $branchCode)
            ->orderByDesc('t.active')
            ->orderByDesc('t.id')
            ->get(['t.terminal_code', 't.user_id', 'u.user_uid', 'u.name'])
            ->groupBy(fn ($t) => strtoupper(trim((string) $t->terminal_code)))
            ->map(fn ($g) => $g->first());

        $rows = $rows->map(function ($r) use ($terminals) {
            $key = strtoupper(trim((string) $r->terminal_code));
            $t = $key !== '' ? $terminals->get($key) : null;

            return array_merge($r->toArray(), [
                'mapped_user_id'   => $t->user_id ?? null,
                'mapped_user_uid'  => $t->user_uid ?? null,    // jaise sm-jpm
                'mapped_user_name' => $t->name ?? null,
            ]);
        });

        return response()->json(['ok' => true, 'branch_code' => $branchCode, 'total' => $rows->count(), 'rows' => $rows]);
    }

    public function store(Request $request)
    {
        $branchCode = $this->resolveBranchCode($request);

        $data = $request->validate([
            'terminal_code' => 'nullable|string|max:20',
            'provider' => 'nullable|string|max:100',
            'terminal_name' => 'nullable|string|max:100',
            'tid' => 'required|string|max:50',
            'mid' => 'required|string|max:50',
            'vpa' => 'nullable|string|max:150',
            'merchant_key' => 'nullable|string|max:255',
            'paytm_base_url' => 'nullable|string|max:255|url',
            'ecr_channel_id' => 'nullable|string|max:50',
            'ecr_app_version' => 'nullable|string|max:20',
            'is_active' => 'nullable|boolean',
        ]);

        $data['branch_code'] = $branchCode;

        $uid = $request->user()->id ?? null;
        $data['created_by'] = $uid;
        $data['updated_by'] = $uid;

        // default inactive if not set
        if (!isset($data['is_active'])) $data['is_active'] = 0;

        // merchant_key ab plain hi save hoga — model mutator bhi disable kar diya gaya h,
        // jo value frontend se aayegi wahi as-is DB me jaayegi (5-10 store testing tak).
        $row = MstEdc::create($data);

        // 🔥 Naya row bana, agar isi mid+tid ka koi purana cache pada ho (rare) to clear karo
        $this->forgetEdcCache($row->mid, $row->tid);

        return response()->json(['ok' => true, 'msg' => 'Created', 'row' => $row]);
    }

    public function update(Request $request, $id)
    {
        $branchCode = $this->resolveBranchCode($request);

        $data = $request->validate([
            'terminal_code' => 'nullable|string|max:20',
            'provider' => 'nullable|string|max:100',
            'terminal_name' => 'nullable|string|max:100',
            'tid' => 'required|string|max:50',
            'mid' => 'required|string|max:50',
            'vpa' => 'nullable|string|max:150',
            'merchant_key' => 'nullable|string|max:255',
            'paytm_base_url' => 'nullable|string|max:255|url',
            'ecr_channel_id' => 'nullable|string|max:50',
            'ecr_app_version' => 'nullable|string|max:20',
            'is_active' => 'nullable|boolean',
        ]);

        $row = MstEdc::where('id', $id)
            ->where('branch_code', $branchCode)
            ->firstOrFail();

        // update se pehle purana mid/tid save kar lo — agar user inhe change kare
        // to purani cache key bhi clear karni padegi
        $oldMid = $row->mid;
        $oldTid = $row->tid;

        $data['updated_by'] = $request->user()->id ?? null;

        // merchant_key ab plain hi save/update hoga (model mutator disable)
        $row->update($data);

        // 🔥 IMPORTANT: cache clear karo taaki PaytmEcrController fresh row
        // (naya paytm_base_url / merchant_key) turant use kare, 1hr wait na kare.
        $this->forgetEdcCache($oldMid, $oldTid);
        $this->forgetEdcCache($row->mid, $row->tid); // agar mid/tid bhi badla ho

        return response()->json(['ok' => true, 'msg' => 'Updated', 'row' => $row]);
    }

    public function destroy(Request $request, $id)
    {
        $branchCode = $this->resolveBranchCode($request);

        $row = MstEdc::where('id', $id)
            ->where('branch_code', $branchCode)
            ->firstOrFail();

        $mid = $row->mid;
        $tid = $row->tid;

        $row->delete();

        // 🔥 Deleted row ka cache bhi clear karo warna purana object serve hota rahega
        $this->forgetEdcCache($mid, $tid);

        return response()->json(['ok' => true, 'msg' => 'Deleted']);
    }

    // ✅ Activate one machine (counter-wise)
    public function activate(Request $request, $id)
    {
        $branchCode = $this->resolveBranchCode($request);

        $target = MstEdc::where('id', $id)
            ->where('branch_code', $branchCode)
            ->firstOrFail();

        DB::transaction(function () use ($target, $branchCode, $request) {

            $q = MstEdc::where('branch_code', $branchCode);

            // only one active per counter
            if (!empty($target->terminal_code)) {
                $q->where('terminal_code', $target->terminal_code);
            }

            // 🔥 Activate/deactivate hone waale saare rows ka cache clear karo
            $affected = $q->get(['mid', 'tid']);
            foreach ($affected as $r) {
                $this->forgetEdcCache($r->mid, $r->tid);
            }

            $q->update([
                'is_active' => 0,
                'updated_by' => $request->user()->id ?? null
            ]);

            $target->update([
                'is_active' => 1,
                'updated_by' => $request->user()->id ?? null
            ]);
        });

        return response()->json(['ok' => true, 'msg' => 'Activated', 'row' => $target->fresh()]);
    }

    public function active(Request $request)
    {
        $branchCode = $this->resolveBranchCode($request);
        $terminal_code = $request->query('terminal_code');

        $q = MstEdc::where('branch_code', $branchCode)
            ->where('is_active', 1);

        if ($terminal_code) $q->where('terminal_code', $terminal_code);

        $row = $q->orderByDesc('id')->first();

        return response()->json(['ok' => true, 'branch_code' => $branchCode, 'row' => $row]);
    }
}