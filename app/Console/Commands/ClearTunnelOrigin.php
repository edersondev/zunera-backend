<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Access\ActiveTunnelOriginStore;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

final class ClearTunnelOrigin extends Command
{
    protected $signature = 'access:tunnel:clear {origin?}';

    protected $description = 'Immediately revoke the active public tunnel origin.';

    public function handle(ActiveTunnelOriginStore $store): int
    {
        try {
            $cleared = $store->clear($this->argument('origin'));
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line($cleared ? 'Tunnel origin cleared.' : 'Tunnel origin unchanged.');

        return self::SUCCESS;
    }
}
