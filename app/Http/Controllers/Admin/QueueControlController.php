<?php

namespace App\Http\Controllers\Admin;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;

class QueueControlController extends Controller
{
    protected function artisanCmd(): string
    {
        $php     = PHP_BINARY;                  // current PHP executable (full path)
        $artisan = base_path('artisan');        // absolute path to artisan

        return "{$php} {$artisan}";
    }

    public function startPosQueue()
    {
        $command = $this->artisanCmd() . " queue:work redis --queue=pos_transactions";

        pclose(popen("start /B " . $command, "r"));

        return response()->json([
            'success' => true,
            'message' => 'POS Queue Started',
            'command' => $command,
        ]);
    }

    public function startStockQueue()
    {
        $command = $this->artisanCmd() . " queue:work redis --queue=stock_sync";

        pclose(popen("start /B " . $command, "r"));

        return response()->json([
            'success' => true,
            'message' => 'Stock Queue Started',
            'command' => $command,
        ]);
    }

    public function runOncePos()
    {
        $command = $this->artisanCmd() . " queue:work redis --queue=pos_transactions --once";

        $output = shell_exec($command);

        return response()->json([
            'success' => true,
            'message' => 'POS Queue Executed Once',
            'command' => $command,
            'output'  => $output,
        ]);
    }

    public function stopAll()
    {
        $command = "taskkill /F /IM php.exe";

        $output = shell_exec($command);

        return response()->json([
            'success' => true,
            'message' => 'All Workers Stopped',
            'command' => $command,
            'output'  => $output,
        ]);
    }
}