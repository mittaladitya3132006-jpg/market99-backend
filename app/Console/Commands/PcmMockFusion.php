<?php

namespace App\Console\Commands;

use App\Services\Pcm\Fusion\FusionClient;
use App\Services\Pcm\Fusion\MockFusionClient;
use Illuminate\Console\Command;

/**
 * Test helper for PCM_FUSION_DRIVER=mock
 *   php artisan pcm:mock-fusion seed              issue Rs 15,000 to CC-ST001/CC-ST002 and post the Lajpat Nagar test lines
 *   php artisan pcm:mock-fusion issue CC-ST001 12000
 *   php artisan pcm:mock-fusion approve            Finance approves every pending journal (posts it)
 *   php artisan pcm:mock-fusion reject PCM-2026-000003-01 "Wrong account"
 */
class PcmMockFusion extends Command
{
    protected $signature = 'pcm:mock-fusion {action} {arg1?} {arg2?}';
    protected $description = 'Simulate Oracle Fusion for PCM testing';

    public function handle(FusionClient $client): int
    {
        if (! $client instanceof MockFusionClient) {
            $this->error('PCM_FUSION_DRIVER is not mock');
            return self::FAILURE;
        }
        $s = $client->load();
        switch ($this->argument('action')) {
            case 'seed':
                $s = ['issued' => ['CC-ST001' => 15000, 'CC-ST002' => 15000, 'CC-ST003' => 0], 'journals' => [
                    'PCM-2026-000002-01' => ['cost_center' => 'CC-ST002', 'amount' => 2400, 'status' => 'POSTED', 'doc_no' => 'JE-ST002-7'],
                    'PCM-2026-000002-02' => ['cost_center' => 'CC-ST002', 'amount' => 3000, 'status' => 'POSTED', 'doc_no' => 'JE-ST002-8'],
                    'PCM-2026-000002-03' => ['cost_center' => 'CC-ST002', 'amount' => 4500, 'status' => 'POSTED', 'doc_no' => 'JE-ST002-9'],
                ]];
                break;
            case 'issue':
                $cc = (string) $this->argument('arg1');
                $s['issued'][$cc] = ($s['issued'][$cc] ?? 0) + (float) $this->argument('arg2');
                break;
            case 'approve':
                foreach ($s['journals'] as $ref => $j) {
                    if ($j['status'] === 'PENDING') {
                        $s['journals'][$ref]['status'] = 'POSTED';
                        $s['journals'][$ref]['doc_no'] = 'JE-' . substr(md5($ref), 0, 8);
                    }
                }
                break;
            case 'reject':
                $ref = (string) $this->argument('arg1');
                $s['journals'][$ref]['status'] = 'REJECTED';
                $s['journals'][$ref]['message'] = (string) $this->argument('arg2');
                break;
            default:
                $this->error('Use seed | issue | approve | reject');
                return self::FAILURE;
        }
        $client->save($s);
        $this->info('Mock Fusion updated');

        return self::SUCCESS;
    }
}
