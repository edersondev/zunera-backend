<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Access\ActiveTunnelOriginStore;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

final class SetTunnelOrigin extends Command
{
    protected $signature = 'access:tunnel:set {origin}';

    protected $description = 'Trust one public HTTPS tunnel origin for 60 seconds.';

    public function handle(ActiveTunnelOriginStore $store): int
    {
        try {
            $origin = $store->set((string) $this->argument('origin'));
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line('Active tunnel origin: '.$origin);

        return self::SUCCESS;
    }
}
