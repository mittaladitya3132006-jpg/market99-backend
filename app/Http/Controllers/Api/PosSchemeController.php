<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\M99RegOffer;

class PosSchemeController extends Controller
{
    public function sync()
    {
        $schemes = M99RegOffer::where('regStatus', 'active')
            ->select(
                'id',
                'schm_type',
                'schm_camp_nm',
                'schm_camp_grp',
                'group_name',
                'itm_code',
                'start_date',
                'start_day',
                'end_date',
                'end_day',
                'regStatus',
                'branch_code',
                'offerType'
            )
            ->get()
            ->map(function ($row) {

                return [
                    'id'             => $row->id,
                    'schm_type'      => $row->schm_type,
                    'schm_camp_nm'   => $row->schm_camp_nm,
                    'schm_camp_grp'  => $row->schm_camp_grp,
                    'group_name'     => $row->group_name,
                    'itm_code'       => $row->itm_code,

                    // FIXED DATE FORMAT
                    'start_date' => $row->start_date
                        ? $row->start_date->format('Y-m-d')
                        : null,

                    'start_day' => $row->start_day,

                    // FIXED DATE FORMAT
                    'end_date' => $row->end_date
                        ? $row->end_date->format('Y-m-d')
                        : null,

                    'end_day' => $row->end_day,

                    'regStatus' => $row->regStatus,

                    'branch_code' => $row->branch_code,

                    'offerType' => $row->offerType,
                ];
            });

        return response()->json([
            'success' => true,
            'count'   => $schemes->count(),
            'data'    => $schemes
        ]);
    }
}