<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Access\ActiveTunnelOriginStore;
use Illuminate\Console\Command;
use RuntimeException;

final class ClearTunnelOrigin extends Command
{
    protected $signature = 'access:tunnel:clear';

    protected $description = 'Immediately revoke the active public tunnel origin.';

    public function handle(ActiveTunnelOriginStore $store): int
    {
        try {
            $store->clear();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line('Tunnel origin cleared.');

        return self::SUCCESS;
    }
}
