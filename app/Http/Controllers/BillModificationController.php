<?php

namespace App\Http\Controllers;

use App\Services\BillModificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class BillModificationController extends Controller
{
    // Line fields the UI may send. Anything else in a change row is ignored.
    private const LINE_NUMERIC = [
        'qty', 'rate', 'discount', 'mrp', 'tax_percent', 'coupon_discount_amt',
        'saleable_qty', 'subtotal', 'taxable_amount', 'tax_amount',
        'sgst_amount', 'cgst_amount', 'igst_amount',
    ];
    private const LINE_NULLABLE_NUMERIC = ['scheme_value'];
    private const LINE_NULLABLE_INT     = ['offer_type', 'coupon_offer_type'];
    private const LINE_TEXT = [
        'item_code' => 255, 'item_name' => 255, 'print_desc' => 255,
        'scheme_code' => 255, 'schm_type' => 50, 'group_name' => 50,
    ];

    public function __construct(private BillModificationService $service)
    {
    }

    /** GET /bill-modification/search */
    public function search(Request $request): JsonResponse
    {
        $request->validate([
            'fy'              => ['nullable', 'regex:/^\d{8}$/'],
            'branch_code'     => ['nullable', 'string', 'max:10'],
            'terminal_code'   => ['nullable', 'string', 'max:10'],
            'invoice_no'      => ['nullable', 'string', 'max:255'],
            'sync_status'     => ['nullable', 'integer', 'min:0', 'max:255'],
            'modifiable_only' => ['nullable', 'boolean'],
            'date_from'       => ['nullable', 'date'],
            'date_to'         => ['nullable', 'date'],
            'per_page'        => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        // Never return a whole FY: at least one filter is mandatory (filled(0) is true, so sync_status=0 counts)
        $hasFilter = collect(['branch_code', 'terminal_code', 'invoice_no', 'sync_status', 'date_from', 'date_to'])
                ->contains(fn ($k) => filled($request->input($k)))
            || $request->boolean('modifiable_only');

        if (!$hasFilter) {
            return response()->json([
                'success' => false,
                'message' => 'Apply at least one filter to search bills.',
            ], 422);
        }

        return $this->run(fn() => $this->service->search($request->all()));
    }

    /** GET /bill-modification/{fy}/{id} */
    public function show(string $fy, int $id): JsonResponse
    {
        return $this->run(fn() => $this->service->show($fy, $id));
    }

    /** POST /bill-modification/{fy}/{id}/items */
    public function editItems(Request $request, string $fy, int $id): JsonResponse
    {
        $data = $request->validate([
            'reason'            => ['required', 'string', 'min:5', 'max:500'],
            'changes'           => ['required', 'array', 'min:1', 'max:200'],
            'payments'          => ['nullable', 'array', 'max:20'],
            'payments.*.id'     => ['nullable', 'integer'],
            'payments.*.mode'   => ['required_with:payments', 'string', 'max:255'],
            'payments.*.amount' => ['required_with:payments', 'numeric'],
        ] + $this->lineRules());

        $changes = array_map(fn($c) => $this->normalizeChange($c), $data['changes']);

        return $this->run(fn() => $this->service->editItems(
            $fy, $id, $changes, $data['payments'] ?? null, $data['reason'], (int) $request->user()->id
        ));
    }

    /** POST /bill-modification/{fy}/{id}/customer */
    public function editCustomer(Request $request, string $fy, int $id): JsonResponse
    {
        $request->validate([
            'reason'      => ['required', 'string', 'min:5', 'max:500'],
            'customer_id' => ['nullable', 'integer'],
            'gst_number'  => ['nullable', 'string', 'max:50'],
            'gst_address' => ['nullable', 'string', 'max:2000'],
            'gst_mobile'  => ['nullable', 'string', 'max:15'],
            'gst_email'   => ['nullable', 'string', 'max:100'],
        ]);

        // only() keeps just the keys present in the request, so omitted fields stay untouched
        $data = $request->only(['customer_id', 'gst_number', 'gst_address', 'gst_mobile', 'gst_email']);

        return $this->run(fn() => $this->service->editCustomer(
            $fy, $id, $data, $request->input('reason'), (int) $request->user()->id
        ));
    }

    /** POST /bill-modification/{fy}/{id}/tender */
    public function editTender(Request $request, string $fy, int $id): JsonResponse
    {
        $data = $request->validate([
            'reason'            => ['required', 'string', 'min:5', 'max:500'],
            'payments'          => ['required', 'array', 'min:1', 'max:20'],
            'payments.*.id'     => ['nullable', 'integer'],
            'payments.*.mode'   => ['required', 'string', 'max:255'],
            'payments.*.amount' => ['required', 'numeric'],
        ]);

        return $this->run(fn() => $this->service->editTender(
            $fy, $id, $data['payments'], $data['reason'], (int) $request->user()->id
        ));
    }

    /** POST /bill-modification/{fy}/{id}/cancel */
    public function cancel(Request $request, string $fy, int $id): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        return $this->run(fn() => $this->service->cancel(
            $fy, $id, $data['reason'], (int) $request->user()->id
        ));
    }

    /* ------------------------------------------------------------------ */

    private function lineRules(): array
    {
        $rules = [
            'changes.*.id'     => ['required', 'integer'],
            'changes.*.remove' => ['nullable', 'boolean'],
        ];
        foreach (self::LINE_NUMERIC as $k) {
            $rules["changes.*.$k"] = ['nullable', 'numeric'];
        }
        foreach (self::LINE_NULLABLE_NUMERIC as $k) {
            $rules["changes.*.$k"] = ['nullable', 'numeric'];
        }
        foreach (self::LINE_NULLABLE_INT as $k) {
            $rules["changes.*.$k"] = ['nullable', 'integer'];
        }
        foreach (self::LINE_TEXT as $k => $max) {
            $rules["changes.*.$k"] = ['nullable', 'string', "max:$max"];
        }
        return $rules;
    }

    /**
     * Laravel's ConvertEmptyStringsToNull turns "" into null, so null has to be read per field type:
     *  - numeric:        null = "not sent"            -> dropped
     *  - nullable num:   null = "clear this column"   -> kept as null
     *  - text:           null = "set to empty text"   -> kept as ''
     * The service uses array_key_exists(), so only keys that were really sent may remain.
     */
    private function normalizeChange(array $c): array
    {
        $out = ['id' => (int) $c['id']];

        if (!empty($c['remove'])) {
            $out['remove'] = true;
            return $out;
        }

        foreach (self::LINE_NUMERIC as $k) {
            if (isset($c[$k])) {
                $out[$k] = $c[$k];
            }
        }
        foreach (array_merge(self::LINE_NULLABLE_NUMERIC, self::LINE_NULLABLE_INT) as $k) {
            if (array_key_exists($k, $c)) {
                $out[$k] = $c[$k];
            }
        }
        foreach (array_keys(self::LINE_TEXT) as $k) {
            if (array_key_exists($k, $c)) {
                $out[$k] = trim((string) ($c[$k] ?? ''));
            }
        }

        return $out;
    }

    /** Business-rule failures -> 4xx with a readable message; anything else -> logged 500. */
    private function run(callable $fn): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'data' => $fn()]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\DomainException $e) {
            $status = $e->getCode() === 404 ? 404 : 422;
            return response()->json(['success' => false, 'message' => $e->getMessage()], $status);
        } catch (\Throwable $e) {
            Log::error('BillModification failed: ' . $e->getMessage(), [
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);

            $payload = ['success' => false, 'message' => 'Something went wrong. Please try again.'];
            if (config('app.debug')) {
                // The React UI shows this next to the message
                $payload['detail'] = $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
            }
            return response()->json($payload, 500);
        }
    }
}