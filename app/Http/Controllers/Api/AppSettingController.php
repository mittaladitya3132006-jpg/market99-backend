<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AppSettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Admin screen API for the settings kept by AppSettingsService.
 *
 *   GET /api/admin/app-settings/item-master   current state + who changed it and when
 *   PUT /api/admin/app-settings/item-master   { "send_cost_rates": true|false, "confirm": true }
 *
 * Only the roles in ADMIN_ROLE_IDS can read or change it (everyone else gets 403): the switch decides whether the
 * BUYING prices of all 39,000 items are sent to every cashier PC.
 *
 * Routes (routes/api.php):
 *   Route::middleware('auth:sanctum')->prefix('admin/app-settings')->group(function () {
 *       Route::get('/item-master', [AppSettingController::class, 'showItemMaster']);
 *       Route::put('/item-master', [AppSettingController::class, 'updateItemMaster'])->middleware('throttle:10,1');
 *   });
 */
class AppSettingController extends Controller
{
    /** roles.id of the people who may see and change it: 1 = Super Admin, 5 = Admin */
    private const ADMIN_ROLE_IDS = [1, 5];

    public function __construct(private AppSettingsService $settings)
    {
    }

    private function canManage(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && in_array((int) ($user->role_id ?? 0), self::ADMIN_ROLE_IDS, true);
    }

    private function forbidden()
    {
        return response()->json(['success' => false, 'message' => 'You are not allowed to manage this setting.'], 403);
    }

    private function state(): array
    {
        $cost = $this->settings->itemMasterCost();

        return [
            'send_cost_rates' => $cost['send'],
            'cost_version'    => $cost['version'],
            'history'         => $this->settings->history(20),
        ];
    }

    public function showItemMaster(Request $request)
    {
        if (! $this->canManage($request)) {
            return $this->forbidden();
        }

        return response()->json(['success' => true, 'data' => $this->state()]);
    }

    public function updateItemMaster(Request $request)
    {
        if (! $this->canManage($request)) {
            return $this->forbidden();
        }

        // "confirm" must be sent on purpose: the screen asks the person first, and a stray request can not flip the switch
        $request->validate([
            'send_cost_rates' => ['required', 'boolean'],
            'confirm'         => ['required', 'accepted'],
        ]);

        $user   = $request->user();
        $result = $this->settings->setSendCostRates($request->boolean('send_cost_rates'), $user, $request->ip());

        if ($result['changed']) {
            Log::warning('Item master cost rates switch changed', [
                'user_id' => $user->id, 'role_id' => $user->role_id ?? null, 'now' => $result['new'], 'version' => $result['version'], 'ip' => $request->ip(),
            ]);
        }

        return response()->json([
            'success' => true,
            'changed' => $result['changed'],
            'message' => $result['changed']
                ? ($result['new'] ? 'Terminals will now receive the buying prices (each does one full refresh within about 30 minutes).' : 'Terminals no longer receive the buying prices (each clears them within about 30 minutes).')
                : 'Nothing changed: the switch already had this value.',
            'data'    => $this->state(),
        ]);
    }
}