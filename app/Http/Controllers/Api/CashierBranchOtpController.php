<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class CashierBranchOtpController extends Controller
{
    // ========== NEW: Get users by branch code ==========
    public function getBranchUsers(Request $request)
    {
        try {
            $request->validate([
                'branch_code' => 'required|string'
            ]);
            
            $branchCode = $request->branch_code;
            
            // Get unique users from pos_terminals for this branch
            $users = DB::table('pos_terminals')
                ->where('branch_code', $branchCode)
                ->where('active', 1)
                ->select('user_id as id', 'terminal_code')
                ->distinct()
                ->get();
            
            if ($users->isEmpty()) {
                return response()->json([
                    'success' => true,
                    'data' => [],
                    'message' => 'No active users found for this branch'
                ]);
            }
            
            // Get user details from users table
            $userIds = $users->pluck('id')->toArray();
            
            $userDetails = DB::table('users')
                ->whereIn('id', $userIds)
                ->select('id', 'name', 'email', 'user_uid')
                ->get()
                ->keyBy('id');
            
            // Merge data
            $result = [];
            foreach ($users as $user) {
                $details = $userDetails->get($user->id);
                $result[] = [
                    'id' => $user->id,
                    'user_id' => $user->id,
                    'name' => $details->name ?? "Cashier {$user->id}",
                    'email' => $details->email ?? null,
                    'user_uid' => $details->user_uid ?? null,
                    'terminal_code' => $user->terminal_code
                ];
            }
            
            return response()->json([
                'success' => true,
                'data' => $result,
                'total' => count($result)
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }
    
    // ========== EXISTING: Generate monthly OTPs ==========
    public function generateMonthlyOtps(Request $request)
    {
        try {
            $request->validate([
                'branch_code' => 'required|string'
            ]);
            
            $branchCode = $request->branch_code;
            
            $now = Carbon::now();
            $currentMonth = $now->month;
            $currentYear = $now->year;
            $currentMonthYear = $currentMonth . '_' . $currentYear;
            $currentMonthName = $now->format('F Y'); 
            
            $existingCount = DB::table('cashier_branch_otp')
                ->where('branch_code', $branchCode)
                ->where('month_year', $currentMonthYear)
                ->count();
            
            if ($existingCount > 0) {
                $otps = DB::table('cashier_branch_otp')
                    ->where('branch_code', $branchCode)
                    ->where('month_year', $currentMonthYear)
                    ->orderBy('user_id')
                    ->orderBy('otp_date')
                    ->get();
                
                return response()->json([
                    'success' => true,
                    'message' => "OTPs already exist for {$currentMonthName}. No new generation needed.",
                    'action' => 'already_exists',
                    'current_month' => $currentMonthName,
                    'total_otps' => $existingCount,
                    'data' => $otps
                ]);
            }
            
            $deletedCount = DB::table('cashier_branch_otp')
                ->where('branch_code', $branchCode)
                ->where('month_year', '!=', $currentMonthYear)
                ->delete();
            
            $cashiers = DB::table('pos_terminals')
                ->where('branch_code', $branchCode)
                ->where('active', 1)
                ->select('user_id', 'terminal_code')
                ->distinct()
                ->get();
            
            if ($cashiers->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No active cashiers found for this branch'
                ]);
            }
            
            $daysInMonth = Carbon::create($currentYear, $currentMonth)->daysInMonth;
            $generatedCount = 0;
            $generatedOtps = [];
            
            foreach ($cashiers as $cashier) {
                for ($day = 1; $day <= $daysInMonth; $day++) {
                    $otpDate = Carbon::create($currentYear, $currentMonth, $day);
                    
                    $otp = $this->generateUniqueOtp($branchCode, $cashier->user_id, $otpDate);
                    
                    DB::table('cashier_branch_otp')->insert([
                        'branch_code' => $branchCode,
                        'user_id' => $cashier->user_id,
                        'otp' => $otp,
                        'otp_date' => $otpDate->format('Y-m-d'),
                        'month_year' => $currentMonthYear,
                        'month' => $currentMonth,
                        'year' => $currentYear,
                        'is_used' => 0,
                        'created_at' => now(),
                        'updated_at' => now()
                    ]);
                    
                    $generatedOtps[] = [
                        'user_id' => $cashier->user_id,
                        'date' => $otpDate->format('Y-m-d'),
                        'otp' => $otp
                    ];
                    $generatedCount++;
                }
            }
            
            return response()->json([
                'success' => true,
                'message' => "OTPs generated successfully for {$currentMonthName}",
                'action' => 'new_generation',
                'current_month' => $currentMonthName,
                'previous_data_deleted' => $deletedCount,
                'total_cashiers' => count($cashiers),
                'total_days' => $daysInMonth,
                'total_otps_generated' => $generatedCount,
                'data_summary' => [
                    'branch_code' => $branchCode,
                    'month' => $currentMonthName,
                    'cashiers' => $cashiers->pluck('user_id'),
                    'sample_otps' => array_slice($generatedOtps, 0, 5) 
                ]
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile()
            ], 500);
        }
    }
    
    private function generateUniqueOtp($branchCode, $userId, $date)
    {
        do {
            $otp = str_pad(rand(0, 999999), 6, '0', STR_PAD_LEFT);
            
            $exists = DB::table('cashier_branch_otp')
                ->where('otp', $otp)
                ->where('otp_date', $date->format('Y-m-d'))
                ->exists();
        } while ($exists);
        
        return $otp;
    }
     
    public function forceRegenerate(Request $request)
    {
        try {
            $request->validate([
                'branch_code' => 'required|string'
            ]);
            
            $branchCode = $request->branch_code;
            $now = Carbon::now();
            $currentMonthYear = $now->month . '_' . $now->year;
            
            DB::table('cashier_branch_otp')
                ->where('branch_code', $branchCode)
                ->where('month_year', $currentMonthYear)
                ->delete();
            
            return $this->generateMonthlyOtps($request);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }
    
    public function getTodayOtp(Request $request)
    {
        try {
            $request->validate([
                'branch_code' => 'required|string',
                'user_id' => 'required|integer'
            ]);
            
            $today = Carbon::now()->format('Y-m-d');
            
            $otpRecord = DB::table('cashier_branch_otp')
                ->where('branch_code', $request->branch_code)
                ->where('user_id', $request->user_id)
                ->where('otp_date', $today)
                ->first();
                
            if (!$otpRecord) {
                return response()->json([
                    'success' => false,
                    'message' => 'No OTP found for today. Please run generate-monthly API first.'
                ]);
            }
            
            return response()->json([
                'success' => true,
                'data' => $otpRecord
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }
    
    public function verifyOtp(Request $request)
    {
        try {
            $request->validate([
                'branch_code' => 'required|string',
                'user_id' => 'required|integer',
                'otp' => 'required|string|size:6'
            ]);
            
            $today = Carbon::now()->format('Y-m-d');
            
            $otpRecord = DB::table('cashier_branch_otp')
                ->where('branch_code', $request->branch_code)
                ->where('user_id', $request->user_id)
                ->where('otp', $request->otp)
                ->where('otp_date', $today)
                ->where('is_used', 0)
                ->first();
                
            if (!$otpRecord) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid or expired OTP'
                ]);
            }
            
            DB::table('cashier_branch_otp')
                ->where('id', $otpRecord->id)
                ->update([
                    'is_used' => 1,
                    'used_at' => now()
                ]);
                
            return response()->json([
                'success' => true,
                'message' => 'OTP verified successfully'
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }
    
    public function viewOtps(Request $request)
    {
        try {
            $branchCode = $request->get('branch_code');
            $userId = $request->get('user_id');
            $date = $request->get('date');
            
            $query = DB::table('cashier_branch_otp')
                ->select('id', 'branch_code', 'user_id', 'otp', 'otp_date', 'month_year', 'month', 'year', 'is_used', 'used_at', 'created_at')
                ->orderBy('otp_date', 'asc')
                ->orderBy('user_id');
            
            if ($branchCode) {
                $query->where('branch_code', $branchCode);
            }
            if ($userId) {
                $query->where('user_id', $userId);
            }
            if ($date) {
                $query->where('otp_date', $date);
            }
            
            $otps = $query->get();
            
            return response()->json([
                'success' => true,
                'total_records' => count($otps),
                'filters_applied' => [
                    'branch_code' => $branchCode,
                    'user_id' => $userId,
                    'date' => $date
                ],
                'data' => $otps
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }
}