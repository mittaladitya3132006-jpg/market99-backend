<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

class DepartmentController extends Controller
{
    /**
     * Return the distinct list of departments from m99itemmaster.
     *
     * Response shape kept as [{id, name}, ...] so the frontend dropdown
     * (BranchSearchSelect-style components) doesn't need special-casing —
     * `id` and `name` are both the department string itself since there's
     * no separate department master table.
     *
     * NOTE: adjust the column name below ('department') if your
     * m99itemmaster schema calls it something else (e.g. dept_name, dept_code).
     */
    public function index(): JsonResponse
    {
        try {
            $departments = DB::table('m99itemmaster')
                ->select('department')
                ->whereNotNull('department')
                ->where('department', '!=', '')
                ->distinct()
                ->orderBy('department')
                ->pluck('department');

            $rows = $departments->map(fn ($dept) => [
                'id' => $dept,
                'name' => $dept,
            ])->values();

            return response()->json([
                'success' => true,
                'rows' => $rows,
            ]);
        } catch (Throwable $e) {
            \Log::error('DepartmentController@index failed: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Departments fetch failed',
            ], 500);
        }
    }
}