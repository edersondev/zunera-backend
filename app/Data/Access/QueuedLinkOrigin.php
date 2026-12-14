<?php

declare(strict_types=1);

namespace App\Data\Access;

use App\Services\Access\ActiveTunnelOriginStore;
use RuntimeException;

final readonly class QueuedLinkOrigin
{
    public function __construct(
        public string $mode,
        public ?string $localOrigin,
    ) {}

    public function resolve(ActiveTunnelOriginStore $store): string
    {
        if ($this->mode === 'local' && $this->localOrigin !== null) {
            return $this->localOrigin;
        }

        if ($this->mode === 'external' && ($origin = $store->current()) !== null) {
            return $origin;
        }

        throw new RuntimeException('Active tunnel origin unavailable for queued authentication link.');
    }
}
