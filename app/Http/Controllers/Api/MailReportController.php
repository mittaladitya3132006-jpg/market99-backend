<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\MailReport;

class MailReportController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | List All Mail Reports
    |--------------------------------------------------------------------------
    */

    public function index(Request $request)
    {
        $query = MailReport::query();

        /*
        |--------------------------------------------------------------------------
        | Search
        |--------------------------------------------------------------------------
        */

        if ($request->filled('search')) {

            $search = $request->search;

            $query->where(function ($q) use ($search) {

                $q->where('report_key', 'LIKE', "%{$search}%")
                    ->orWhere('report_name', 'LIKE', "%{$search}%")
                    ->orWhere('mail_group', 'LIKE', "%{$search}%")
                    ->orWhere('from_email', 'LIKE', "%{$search}%")
                    ->orWhere('subject', 'LIKE', "%{$search}%");
            });
        }

        /*
        |--------------------------------------------------------------------------
        | Filter By Status
        |--------------------------------------------------------------------------
        */

        if ($request->filled('is_active')) {

            $query->where(
                'is_active',
                $request->is_active
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Filter By Mail Group
        |--------------------------------------------------------------------------
        */

        if ($request->filled('mail_group')) {

            $query->where(
                'mail_group',
                $request->mail_group
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Get Data
        |--------------------------------------------------------------------------
        */

        $reports = $query
            ->orderBy('id', 'desc')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'message' => 'Mail reports fetched successfully.',
            'data' => $reports,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Store Mail Report
    |--------------------------------------------------------------------------
    */

    public function store(Request $request)
    {
        $validated = $request->validate([

            'report_key' => 'required|string|max:255|unique:mail_reports,report_key',

            'report_name' => 'required|string|max:255',

            'mail_group' => 'nullable|string|max:255',

            'from_email' => 'nullable|email|max:255',

            'from_name' => 'nullable|string|max:255',

            'recipients' => 'required|string',

            'cc' => 'nullable|string',

            'bcc' => 'nullable|string',

            'subject' => 'required|string|max:255',

            'is_active' => 'required|boolean',
        ]);

        $report = MailReport::create($validated);

        return response()->json([

            'success' => true,

            'message' => 'Mail report created successfully.',

            'data' => $report,

        ], 201);
    }

    /*
    |--------------------------------------------------------------------------
    | Show Single Mail Report
    |--------------------------------------------------------------------------
    */

    public function show($id)
    {
        $report = MailReport::find($id);

        if (!$report) {

            return response()->json([

                'success' => false,

                'message' => 'Mail report not found.',

            ], 404);
        }

        return response()->json([

            'success' => true,

            'message' => 'Mail report fetched successfully.',

            'data' => $report,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Update Mail Report
    |--------------------------------------------------------------------------
    */

    public function update(Request $request, $id)
    {
        $report = MailReport::find($id);

        if (!$report) {

            return response()->json([

                'success' => false,

                'message' => 'Mail report not found.',

            ], 404);
        }

        $validated = $request->validate([

            'report_key' => 'required|string|max:255|unique:mail_reports,report_key,' . $id,

            'report_name' => 'required|string|max:255',

            'mail_group' => 'nullable|string|max:255',

            'from_email' => 'nullable|email|max:255',

            'from_name' => 'nullable|string|max:255',

            'recipients' => 'required|string',

            'cc' => 'nullable|string',

            'bcc' => 'nullable|string',

            'subject' => 'required|string|max:255',

            'is_active' => 'required|boolean',
        ]);

        $report->update($validated);

        return response()->json([

            'success' => true,

            'message' => 'Mail report updated successfully.',

            'data' => $report,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Delete Mail Report
    |--------------------------------------------------------------------------
    */

    public function destroy($id)
    {
        $report = MailReport::find($id);

        if (!$report) {

            return response()->json([

                'success' => false,

                'message' => 'Mail report not found.',

            ], 404);
        }

        $report->delete();

        return response()->json([

            'success' => true,

            'message' => 'Mail report deleted successfully.',
        ]);
    }
}