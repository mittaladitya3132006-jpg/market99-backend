<?php

namespace App\Console\Commands;

use App\Services\ItemMasterSyncService;
use Illuminate\Console\Command;

class ItemMasterSyncCommand extends Command
{
    protected $signature = 'sync:item-master
                            {item_code? : sync only this item (the rest of the table is not touched)}
                            {--full : fetch every item, then remove the ones the server no longer has}';

    protected $description = 'Sync item master from remote API (incremental by default)';

    public function handle(ItemMasterSyncService $itemMasterSyncService): int
    {
        ini_set('memory_limit', '1024M');
        set_time_limit(0);

        $itemCode = $this->argument('item_code');
        $full     = (bool) $this->option('full');

        if ($full && !empty($itemCode)) {
            $this->error('--full can not be used together with an item code.');

            return self::INVALID;
        }

        $this->info(
            !empty($itemCode)
                ? "Starting sync of item {$itemCode}..."
                : ($full ? 'Starting FULL item master sync...' : 'Starting item master sync (incremental once a watermark exists)...')
        );

        $result = $itemMasterSyncService->sync(!empty($itemCode) ? $itemCode : null, $full);

        if (!($result['success'] ?? false)) {
            $this->error($result['message'] ?? 'Sync failed');

            return self::FAILURE;
        }

        $this->info($result['message'] ?? 'Sync completed successfully.');
        $this->line('Mode: ' . ($result['mode'] ?? 'unknown') . (!empty($result['since']) ? ' (since ' . $result['since'] . ')' : ''));
        $this->line('API Calls: ' . ($result['api_calls'] ?? 0));
        $this->line('Total saved: ' . ($result['total_saved'] ?? 0));

        if (($result['mode'] ?? null) === 'full') {
            $this->line('Removed (no longer on the server): ' . ($result['removed'] ?? 0));
        }
        if (($result['skipped_blank'] ?? 0) > 0) {
            $this->warn('Skipped items without an item code: ' . $result['skipped_blank']);
        }
        if (array_key_exists('watermark_saved', $result) && $result['watermark_saved'] === false) {
            $this->warn('The watermark could not be saved (is the sync_state table created?): every run will be a full run.');
        }

        return self::SUCCESS;
    }
}