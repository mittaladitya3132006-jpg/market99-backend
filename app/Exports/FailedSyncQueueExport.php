<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

class FailedSyncQueueExport implements FromCollection, WithHeadings
{
    protected $rows;

    public function __construct(Collection $rows)
    {
        $this->rows = $rows;
    }

    public function collection()
    {
        return $this->rows->map(function ($row) {
            return [
                'id' => $row->id,
                'local_queue_id' => $row->local_queue_id,
                'ref_id' => $row->ref_id,
                'type' => $row->type,
                'invoice_no' => $row->invoice_no,
                'branch_code' => $row->branch_code,
                'terminal_code' => $row->terminal_code,
                'user_id' => $row->user_id,
                'customer_id' => $row->customer_id,
                'retry_count' => $row->retry_count,
                'local_status' => $row->local_status,
                'failed_reason' => $row->failed_reason,
                'error_message' => $row->error_message,
                'archived_from_device_uid' => $row->archived_from_device_uid,
                'archived_at' => $row->archived_at,
                'created_at' => $row->created_at,
            ];
        });
    }

    public function headings(): array
    {
        return [
            'ID',
            'Local Queue ID',
            'Ref ID',
            'Type',
            'Invoice No',
            'Branch Code',
            'Counter Code',
            'User ID',
            'Customer ID',
            'Retry Count',
            'Local Status',
            'Failed Reason',
            'Error Message',
            'Device UID',
            'Archived At',
            'Created At',
        ];
    }
}