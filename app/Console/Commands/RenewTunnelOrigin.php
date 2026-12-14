<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Access\ActiveTunnelOriginStore;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

final class RenewTunnelOrigin extends Command
{
    protected $signature = 'access:tunnel:renew {origin}';

    protected $description = 'Renew the exact active tunnel origin lease.';

    public function handle(ActiveTunnelOriginStore $store): int
    {
        try {
            if (! $store->renew((string) $this->argument('origin'))) {
                $this->error('Tunnel origin is not the current unexpired origin.');

                return self::FAILURE;
            }
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line('Tunnel origin lease renewed.');

        return self::SUCCESS;
    }
}
