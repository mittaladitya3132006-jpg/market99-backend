<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesStoreOrg;
use App\Services\Oracle\StoreIncomingShipmentService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Read-only: store orgs, incoming shipments (live Oracle), shipment detail */
class StoreReceiptController extends Controller
{
    use ResolvesStoreOrg;

    public function __construct(private StoreIncomingShipmentService $service) {}

    /** GET /api/store-receipt/orgs?refresh=1 — Oracle inventory orgs (6 ghante cache) */
    public function orgs(Request $request): JsonResponse
    {
        if ($locked = $this->lockedOrg($request)) {
            return response()->json(['orgs' => [['code' => $locked, 'name' => $locked]], 'locked' => true]);
        }
        return response()->json(['orgs' => $this->service->storeOrgs($request->boolean('refresh')), 'locked' => false]);
    }

    /** GET /api/store-receipt/incoming?org=HYDFSM&from_date=2026-09-01&to_date=2026-10-31&refresh=1 */
    public function incoming(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date'   => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ], [
            'from_date.required'     => 'From date is required',
            'to_date.required'       => 'To date is required',
            'to_date.after_or_equal' => 'To date cannot be before From date',
        ]);

        $max  = (int) config('wms.incoming_max_range_days', 366);
        $days = \Carbon\Carbon::parse($data['from_date'])->diffInDays(\Carbon\Carbon::parse($data['to_date']));
        abort_if($days > $max, 422, "Date range cannot be more than {$max} days");

        $org = $this->resolveOrg($request);

        return self::oracle(function () use ($org, $request, $data) {
            try {
                return $this->service->incomingShipments(
                    $org, $request->boolean('refresh'), $data['from_date'], $data['to_date']
                );
            } catch (\RuntimeException $e) {
                Log::error('Approved shipment lookup failed', ['org' => $org, 'e' => $e->getMessage()]);
                abort(503, 'Warehouse approval list is unavailable right now. Please try again in a moment.');
            }
        });
    }

    /** GET /api/store-receipt/incoming/{shipment}?org=HYDFSM */
    public function show(Request $request, string $shipment): JsonResponse
    {
        abort_unless(preg_match('/^[A-Za-z0-9\-_]{1,30}$/', $shipment), 422, 'Invalid shipment number');
        $org = $this->resolveOrg($request);

        return self::oracle(function () use ($org, $shipment) {
            $data = $this->service->shipmentDetail($org, $shipment);
            abort_if(empty($data['lines']), 404, "Shipment {$shipment} has no open lines for {$org}");
            return $data;
        });
    }

    /** Oracle errors → readable JSON (session controller bhi use karta hai) */
    public static function oracle(callable $fn): JsonResponse
    {
        try {
            return response()->json($fn());
        } catch (ConnectionException $e) {
            Log::error('Oracle unreachable', ['e' => $e->getMessage()]);
            return response()->json(['message' => 'Could not connect to Oracle. Please try Refresh again in a moment.'], 504);
        } catch (RequestException $e) {
            $detail = $e->response->json('detail') ?? $e->response->json('title') ?? $e->response->body();
            Log::error('Oracle error', ['status' => $e->response->status(), 'body' => $detail]);
            return response()->json(['message' => 'Oracle rejected the request: ' . str($detail)->limit(300)], 502);
        }
    }
}