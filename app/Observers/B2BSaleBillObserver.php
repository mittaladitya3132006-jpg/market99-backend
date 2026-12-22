<?php

namespace App\Observers;

use App\Jobs\ProcessB2BSaleBillJob;

class B2BSaleBillObserver
{
    /**
     * Handle the SaleBill "created" event.
     */
    public function created($saleBill): void
    {
        // Convert model or array data and dispatch job
        $data = is_array($saleBill) ? $saleBill : $saleBill->toArray();
        ProcessB2BSaleBillJob::dispatch($data);
    }

    /**
     * Handle the SaleBill "updated" event (e.g. status changed to APPROVED).
     */
    public function updated($saleBill): void
    {
        $status = is_array($saleBill) ? ($saleBill['status'] ?? null) : ($saleBill->status ?? null);
        $wasStatusChanged = is_array($saleBill) ? true : $saleBill->isDirty('status');

        if ($status === 'APPROVED' && $wasStatusChanged) {
            $data = is_array($saleBill) ? $saleBill : $saleBill->toArray();
            ProcessB2BSaleBillJob::dispatch($data);
        }
    }
}
