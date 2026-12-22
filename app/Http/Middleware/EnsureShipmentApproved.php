<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Concerns\ResolvesStoreOrg;
use App\Services\Oracle\ApprovedShipmentService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Warehouse-approved shipment hi receive / lines ho sakti hai.
 * UI list filter sirf dikhana rokta hai; ye guard seedha API call bhi rokta hai.
 * Org controller jaisa hi resolve hota hai (user ki branch lock, warna ?org= / body org).
 */
class EnsureShipmentApproved
{
    use ResolvesStoreOrg;

    public function __construct(private ApprovedShipmentService $approved) {}

    public function handle(Request $request, Closure $next): Response
    {
        $shipmentNo = trim((string) $request->route('shipment'));
        abort_unless(preg_match('/^[A-Za-z0-9\-_]{1,30}$/', $shipmentNo), 422, 'Invalid shipment number');

        $org = $this->resolveOrg($request);   // 422 / 403 yahin se, controller jaisa

        // Jo shipment store par pehle se start ho chuka (Receive / Retry / Continue), use rokna nahi hai.
        // DRAFT = sirf lines fetch hui thi, receive start nahi hua, isliye wo approval se guzarega.
        if ($this->alreadyStarted($org, $shipmentNo)) {
            return $next($request);
        }

        try {
            $isApproved = in_array($shipmentNo, $this->approved->approvedShipmentNumbers($org), true);
        } catch (Throwable $e) {
            // Approval API down: unapproved receive na ho, isliye block + clean message
            return response()->json([
                'message' => 'Warehouse approval check is unavailable right now. Please try again in a moment.',
            ], 503);
        }

        if (!$isApproved) {
            return response()->json([
                'message' => "Shipment {$shipmentNo} is not approved by the warehouse team yet.",
            ], 403);
        }

        return $next($request);
    }

    private function alreadyStarted(string $org, string $shipmentNo): bool
    {
        return $this->db()->table('store_receipts')
            ->where('organization_code', $org)
            ->where('shipment_number', $shipmentNo)
            ->whereNotIn('status', ['CANCELLED', 'DRAFT'])
            ->exists();
    }
}