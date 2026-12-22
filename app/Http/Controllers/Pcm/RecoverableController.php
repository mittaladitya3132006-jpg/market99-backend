<?php

namespace App\Http\Controllers\Pcm;

use App\Services\Pcm\BalanceService;
use App\Services\Pcm\RecoverableService;
use Illuminate\Http\Request;

class RecoverableController extends PcmController
{
    public function __construct(private RecoverableService $recoverables) {}

    /** S5 */
    public function index(Request $request)
    {
        return $this->ok($this->recoverables->forStore((int) $this->user($request)->STORE_ID, $request->query('all') !== '1'));
    }

    public function accept(Request $request, int $id, BalanceService $balance)
    {
        $u = $this->user($request);
        $this->recoverables->accept($u, $id);

        return $this->ok(['balance' => $balance->forStore((int) $u->STORE_ID)]);
    }
}
