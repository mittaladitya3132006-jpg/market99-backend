<?php
// app/Http/Controllers/LicenseController.php
namespace App\Http\Controllers;

use App\Models\License;
use App\Models\LicenseHistory;
use App\Models\LicenseRenewal;
use App\Models\LicenseActivation;
use Illuminate\Http\Request;
use Carbon\Carbon;

class LicenseController extends Controller
{
    /**
     * Helper: get current datetime as MSSQL-safe string.
     */
    private function nowStr(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

public function validate(Request $request)
{
    $request->validate([
        'license_key' => 'sometimes|string',
        'device_id'   => 'required|string',
        'device_name' => 'sometimes|string',
    ]);

    // license_key aayi ho to usi se dhoondo (purana/manual flow);
    // nahi aayi to seedha device_id se dhoondo (auto-registered devices —
    // print service ko apni generate-hui key kabhi pata hi nahi hoti).
    $license = $request->license_key
        ? License::where('license_key', $request->license_key)->first()
        : License::where('device_id', $request->device_id)->first();

    if (!$license) {
        return response()->json([
            'success' => false,
            'message' => $request->license_key
                ? 'Invalid license key.'
                : 'No license found for this device.',
        ], 422);
    }

    // Mark as validated
    $license->markAsValidated();

    if (!$license->is_active) {
        $this->logHistory($license->id, 'deactivated', $request);
        return response()->json([
            'success' => false,
            'message' => 'License is inactive.',
        ], 403);
    }

    if ($license->is_expired) {
        $this->logHistory($license->id, 'expired', $request);
        return response()->json([
            'success' => false,
            'message' => 'License has expired. Expiry was: ' . $license->expires_at->format('d M Y'),
            'can_renew' => true,
        ], 403);
    }

    if (is_null($license->device_id)) {
        $existingLicense = License::where('device_id', $request->device_id)
            ->where('is_active', 1)
            ->where('id', '!=', $license->id)
            ->first();

        if ($existingLicense) {
            return response()->json([
                'success' => false,
                'message' => 'This device ID is already registered with another active license.',
            ], 409);
        }

        $license->activate(
            $request->device_id,
            $request->device_name,
            $request->ip()
        );

        $this->logHistory($license->id, 'activated', $request, [
            'device_id'   => $request->device_id,
            'device_name' => $request->device_name,
        ]);

        return response()->json([
            'success'      => true,
            'message'      => 'License activated successfully.',
            'expires_at'   => $license->expires_at?->format('d M Y'),
            'days_left'    => $license->days_left,
            'license_type' => $license->license_type,
        ]);
    }

    if ($license->device_id !== $request->device_id) {
        $this->logHistory($license->id, 'validation_failed', $request, [
            'attempted_device'  => $request->device_id,
            'registered_device' => $license->device_id,
        ]);

        return response()->json([
            'success' => false,
            'message' => 'License is already activated on another device.',
        ], 403);
    }

    $this->logHistory($license->id, 'validated', $request);

    return response()->json([
        'success'      => true,
        'message'      => 'License is valid.',
        'expires_at'   => $license->expires_at?->format('d M Y'),
        'days_left'    => $license->days_left,
        'license_type' => $license->license_type,
    ]);
}

    public function generate(Request $request)
    {
        $request->validate([
            'license_key'    => 'sometimes|string|unique:licenses,license_key',
            'device_id'      => 'required|string',
            'device_name'    => 'sometimes|string',
            'customer_name'  => 'sometimes|string',
            'customer_email' => 'sometimes|email',
            'customer_phone' => 'sometimes|string',
            'duration'       => 'sometimes|integer|min:1|max:60',
            'license_type'   => 'sometimes|in:standard,premium,trial,lifetime',
            'activated_at'   => 'sometimes|date',   // ← NEW
            'notes'          => 'sometimes|string',
        ]);

        // Check if device ID is already associated with an active license
        $existingLicense = License::where('device_id', $request->device_id)
            ->where('is_active', 1) // MSSQL BIT-safe
            ->first();

        if ($existingLicense) {
            return response()->json([
                'success' => false,
                'message' => 'This device ID is already registered with an active license. Device ID: ' . $request->device_id . ' is already bound to license: ' . $existingLicense->license_key,
                'existing_license' => [
                    'license_key' => $existingLicense->license_key,
                    'expires_at'  => $existingLicense->expires_at?->format('d M Y'),
                    'status'      => $existingLicense->status,
                ]
            ], 409);
        }

        // Check if device ID is already associated with an inactive license
        $inactiveLicense = License::where('device_id', $request->device_id)
            ->where('is_active', 0) // MSSQL BIT-safe
            ->first();

        if ($inactiveLicense) {
            return response()->json([
                'success' => false,
                'message' => 'This device ID was previously registered with an inactive license. Please reactivate the existing license or use a different device ID.',
                'existing_license' => [
                    'license_key' => $inactiveLicense->license_key,
                    'expires_at'  => $inactiveLicense->expires_at?->format('d M Y'),
                    'status'      => 'inactive'
                ]
            ], 409);
        }

        $duration  = $request->duration ?? 12;
        $expiresAt = $request->license_type === 'lifetime'
            ? null
            : Carbon::now()->addMonths($duration);

        $isAutoGenerated = empty($request->license_key);

        $license = License::create([
            'license_key'    => $request->license_key ?: $this->generateUniqueLicenseKey(),
            'device_id'      => $request->device_id,
            'device_name'    => $request->device_name,
            'customer_name'  => $request->customer_name,
            'customer_email' => $request->customer_email,
            'customer_phone' => $request->customer_phone,
            'is_active'      => $isAutoGenerated ? 1 : 1,
            'expires_at'     => $expiresAt,
            'activated_at'   => $isAutoGenerated
                ? Carbon::now()                          // auto-generate → current date
                : ($request->activated_at ?? Carbon::now()), // manual → jo request se aaya wahi, warna current date fallback
            'license_type'   => $request->license_type ?? 'standard',
            'notes'          => $request->notes,
        ]);

        $this->logHistory($license->id, 'generated', $request, [
            'duration'     => $duration . ' months',
            'license_type' => $license->license_type,
            'device_id'    => $request->device_id,
            'auto_generated' => $isAutoGenerated,
        ]);

        // Activation record should mirror the license's real state — no point
        // logging an "active" activation for a license that's still pending approval.
        try {
            LicenseActivation::create([
                'license_id'   => $license->id,
                'device_id'    => $request->device_id,
                'device_name'  => $request->device_name,
                'ip_address'   => $request->ip(),
                'user_agent'   => $request->userAgent(),
                'activated_at' => $isAutoGenerated ? null : Carbon::now(),
                'is_active'    => $isAutoGenerated ? 0 : 1,
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to create activation record: ' . $e->getMessage());
        }

        return response()->json([
            'success'    => true,
            'message'    => 'License key successfully generated!',
            'expires_at' => $expiresAt?->format('d M Y'),
            'data'       => $license,
        ], 201);
    }

    /**
     * Generate a unique license key in the format M99-XXXX-XXXX-XXXX.
     * Only used when the caller doesn't supply their own license_key
     * (e.g. the print service auto-registering a new device).
     */
    private function generateUniqueLicenseKey(): string
    {
        do {
            $key = 'M99-' . strtoupper(bin2hex(random_bytes(2))) . '-'
                 . strtoupper(bin2hex(random_bytes(2))) . '-'
                 . strtoupper(bin2hex(random_bytes(2)));
        } while (License::where('license_key', $key)->exists());

        return $key;
    }

    public function renew(Request $request)
    {
        $request->validate([
            'license_key'    => 'required|string',
            'duration'       => 'sometimes|integer|min:1|max:60',
            'amount_paid'    => 'sometimes|numeric|min:0',
            'payment_method' => 'sometimes|string',
            'transaction_id' => 'sometimes|string',
            'notes'          => 'sometimes|string',
        ]);

        $license = License::where('license_key', $request->license_key)->first();

        if (!$license) {
            return response()->json([
                'success' => false,
                'message' => 'License not found.',
            ], 404);
        }

        if (!$license->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot renew an inactive license.',
            ], 403);
        }

        $duration  = $request->duration ?? 12;
        $oldExpiry = $license->expires_at;

        // Calculate new expiry date
        if ($license->expires_at && $license->expires_at->isPast()) {
            // If expired, start from today
            $newExpiry = Carbon::now()->addMonths($duration);
        } else {
            // If still valid, extend from current expiry
            $newExpiry = $license->expires_at->copy()->addMonths($duration);
        }

        $license->expires_at = $newExpiry;
        $license->incrementRenewalCount();
        $license->save();

        // Create renewal record
        LicenseRenewal::create([
            'license_id'      => $license->id,
            'duration_months' => $duration,
            'old_expiry_date' => $oldExpiry,
            'new_expiry_date' => $newExpiry,
            'amount_paid'     => $request->amount_paid ?? 0,
            'payment_method'  => $request->payment_method,
            'transaction_id'  => $request->transaction_id,
            'notes'           => $request->notes,
        ]);

        $this->logHistory($license->id, 'renewed', $request, [
            'old_expiry'     => $oldExpiry?->format('d M Y'),
            'new_expiry'     => $newExpiry->format('d M Y'),
            'duration_added' => $duration . ' months',
        ]);

        return response()->json([
            'success'    => true,
            'message'    => 'License renewed successfully!',
            'old_expiry' => $oldExpiry?->format('d M Y'),
            'new_expiry' => $newExpiry->format('d M Y'),
            'days_added' => $duration * 30,
        ]);
    }

    // Check device ID availability
    public function checkDeviceId(Request $request)
    {
        $request->validate([
            'device_id' => 'required|string',
        ]);

        $existingLicense = License::where('device_id', $request->device_id)
            ->where('is_active', 1) // MSSQL BIT-safe
            ->first();

        if ($existingLicense) {
            return response()->json([
                'available'   => false,
                'message'     => 'Device ID is already in use',
                'license_key' => $existingLicense->license_key,
                'expires_at'  => $existingLicense->expires_at?->format('d M Y'),
            ]);
        }

        return response()->json([
            'available' => true,
            'message'   => 'Device ID is available',
        ]);
    }

    // Reactivate license with device ID
    public function reactivateByDeviceId(Request $request)
    {
        $request->validate([
            'device_id' => 'required|string',
        ]);

        $license = License::where('device_id', $request->device_id)
            ->where('is_active', 0) // MSSQL BIT-safe
            ->first();

        if (!$license) {
            return response()->json([
                'success' => false,
                'message' => 'No inactive license found for this device ID.',
            ], 404);
        }

        $license->is_active = 1; // MSSQL BIT-safe
        $license->save();

        $this->logHistory($license->id, 'reactivated', $request, [
            'device_id' => $request->device_id,
        ]);

        return response()->json([
            'success'     => true,
            'message'     => 'License reactivated successfully!',
            'license_key' => $license->license_key,
            'expires_at'  => $license->expires_at?->format('d M Y'),
        ]);
    }

    public function getHistory(Request $request)
    {
        $request->validate([
            'license_key' => 'required|string',
        ]);

        $license = License::where('license_key', $request->license_key)->first();

        if (!$license) { 
            return response()->json([
                'success' => false,
                'message' => 'License not found.',
            ], 404);
        }

        $history = LicenseHistory::where('license_id', $license->id)
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($item) {
                return [
                    'id'         => $item->id,
                    'action'     => $item->action,
                    'ip_address' => $item->ip_address,
                    'details'    => $item->details,
                    'created_at' => $item->created_at->format('d M Y H:i:s'),
                ];
            });

        $renewals = $license->renewals()->orderBy('created_at', 'desc')->get();

        return response()->json([
            'success'       => true,
            'license_key'   => $license->license_key,
            'history'       => $history,
            'renewals'      => $renewals,
            'total_actions' => $history->count(),
        ]);
    }

    public function getLicenseDetails(Request $request)
    {
        $request->validate([
            'license_key' => 'required|string',
        ]);

        $license = License::where('license_key', $request->license_key)
            ->with(['history', 'renewals', 'activations'])
            ->first();

        if (!$license) {
            return response()->json([
                'success' => false,
                'message' => 'License not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'license_key'       => $license->license_key,
                'device_id'         => $license->device_id,
                'device_name'       => $license->device_name,
                'customer_name'     => $license->customer_name,
                'customer_email'    => $license->customer_email,
                'customer_phone'    => $license->customer_phone,
                'is_active'         => $license->is_active,
                'created_at'        => $license->created_at->format('d M Y H:i:s'),
                'expires_at'        => $license->expires_at?->format('d M Y'),
                'activated_at'      => $license->activated_at?->format('d M Y H:i:s'),
                'last_validated_at' => $license->last_validated_at?->format('d M Y H:i:s'),
                'status'            => $license->status,
                'days_left'         => $license->days_left,
                'validation_count'  => $license->validation_count,
                'renewal_count'     => $license->renewal_count,
                'license_type'      => $license->license_type,
                'total_activations' => $license->activations->count(),
                'total_renewals'    => $license->renewals->count(),
            ]
        ]);
    }

    public function getAllLicenses(Request $request)
    {
        $query = License::query();

        // Apply search filter
        if ($request->has('search') && !empty($request->search)) {
            $query->where(function ($q) use ($request) {
                $q->where('license_key',    'like', '%' . $request->search . '%')
                  ->orWhere('device_id',      'like', '%' . $request->search . '%')
                  ->orWhere('customer_name',  'like', '%' . $request->search . '%')
                  ->orWhere('customer_email', 'like', '%' . $request->search . '%');
            });
        }

        // Apply status filter (MSSQL-safe datetime strings)
        if ($request->has('status') && !empty($request->status)) {
            $nowStr = $this->nowStr();

            switch ($request->status) {
                case 'active':
                    $query->where('is_active', 1)
                        ->where(function ($q) use ($nowStr) {
                            $q->whereNull('expires_at')
                              ->orWhere('expires_at', '>', $nowStr);
                        });
                    break;
                case 'expired':
                    $query->where('is_active', 1)
                          ->where('expires_at', '<', $nowStr);
                    break;
                case 'inactive':
                    $query->where('is_active', 0);
                    break;
                case 'pending_activation':
                    $query->whereNull('device_id');
                    break;
            }
        }

        // Apply license type filter
        if ($request->has('license_type') && !empty($request->license_type)) {
            $query->where('license_type', $request->license_type);
        }

        // Order by latest first
        $query->orderBy('created_at', 'desc');

        // Paginate results
        $perPage  = $request->get('per_page', 10);
        $licenses = $query->paginate($perPage);

        // Add additional attributes to each license
        $licenses->getCollection()->transform(function ($license) {
            $license->status    = $license->status;
            $license->days_left = $license->days_left;
            return $license;
        });

        return response()->json([
            'success' => true,
            'data'    => $licenses,
        ]);
    }

    public function deactivate(Request $request)
    {
        $request->validate([
            'license_key' => 'required|string',
        ]);

        $license = License::where('license_key', $request->license_key)->first();

        if (!$license) {
            return response()->json([
                'success' => false,
                'message' => 'License not found.',
            ], 404);
        }

        $license->is_active = 0;
        $license->save();

        $this->logHistory($license->id, 'deactivated', $request);

        return response()->json([
            'success' => true,
            'message' => 'License deactivated successfully.',
        ]);
    }

    public function reactivate(Request $request)
    {
        $request->validate([
            'license_key' => 'required|string',
        ]);

        $license = License::where('license_key', $request->license_key)->first();

        if (!$license) {
            return response()->json([
                'success' => false,
                'message' => 'License not found.',
            ], 404);
        }

        $license->is_active = 1; 
        $license->save();

        $this->logHistory($license->id, 'reactivated', $request);

        return response()->json([
            'success' => true,
            'message' => 'License reactivated successfully.',
        ]);
    }

    private function logHistory($licenseId, $action, $request, $extraDetails = [])
    {
        $details = array_merge($extraDetails, [
            'user_agent' => $request->userAgent(),
        ]);

        LicenseHistory::create([
            'license_id' => $licenseId,
            'action'     => $action,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'details'    => $details, 
        ]);
    }
}
