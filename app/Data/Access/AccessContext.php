<?php

declare(strict_types=1);

namespace App\Data\Access;

final readonly class AccessContext
{
    public function __construct(
        public string $mode,
        public string $origin,
        public string $host,
        public bool $secure,
    ) {}

    public function queuedLinkOrigin(): QueuedLinkOrigin
    {
        return new QueuedLinkOrigin($this->mode, $this->mode === 'local' ? $this->origin : null);
    }
}
