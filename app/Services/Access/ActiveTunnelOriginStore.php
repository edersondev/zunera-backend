<?php

declare(strict_types=1);

namespace App\Services\Access;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class ActiveTunnelOriginStore
{
    public function __construct(private readonly ?string $path = null) {}

    public function current(): ?string
    {
        $path = $this->filePath();
        if (! is_file($path)) {
            return null;
        }

        try {
            $contents = file_get_contents($path);
            $state = json_decode((string) $contents, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($state) || ! is_string($state['origin'] ?? null) || ! is_int($state['expires_at'] ?? null)) {
                return null;
            }

            if ($state['expires_at'] <= now()->getTimestamp()) {
                return null;
            }

            return $this->normalize($state['origin']) === $state['origin'] ? $state['origin'] : null;
        } catch (JsonException|InvalidArgumentException) {
            return null;
        }
    }

    public function set(string $origin): string
    {
        $normalized = $this->normalize($origin);
        $this->withLock(fn (): bool => $this->write($normalized));

        return $normalized;
    }

    public function renew(string $origin): bool
    {
        $normalized = $this->normalize($origin);

        return $this->withLock(function () use ($normalized, $origin): bool {
            if ($this->current() !== $normalized || $origin !== $normalized) {
                return false;
            }

            $this->write($normalized);

            return true;
        });
    }

    public function clear(?string $expectedOrigin = null): bool
    {
        $expected = $expectedOrigin === null ? null : $this->normalize($expectedOrigin);

        return $this->withLock(function () use ($expected): bool {
            if ($expected !== null && $this->current() !== $expected) {
                return false;
            }

            $path = $this->filePath();
            if (is_file($path) && ! unlink($path)) {
                throw new RuntimeException('Unable to clear active tunnel origin.');
            }

            return true;
        });
    }

    private function normalize(string $origin): string
    {
        if (! preg_match('/\Ahttps:\/\/([A-Za-z0-9.-]+)\z/D', $origin, $matches)) {
            throw new InvalidArgumentException('Expected a bare public HTTPS origin without a port.');
        }

        $host = strtolower($matches[1]);
        $labels = explode('.', $host);
        $lastLabel = end($labels);

        if (count($labels) < 2
            || strlen($host) > 253
            || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || filter_var($host, FILTER_VALIDATE_IP)
            || in_array($lastLabel, ['local', 'localhost', 'internal', 'test', 'invalid', 'example'], true)
            || in_array($host, ['localhost', 'localdomain'], true)) {
            throw new InvalidArgumentException('Expected a public DNS host.');
        }

        return 'https://'.$host;
    }

    private function write(string $origin): bool
    {
        $path = $this->filePath();
        $directory = dirname($path);
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create tunnel origin directory.');
        }

        $temporary = tempnam($directory, '.active-tunnel-');
        if ($temporary === false) {
            throw new RuntimeException('Unable to create tunnel origin temporary file.');
        }

        try {
            $payload = json_encode([
                'origin' => $origin,
                'expires_at' => now()->addSeconds((int) config('access.tunnel_lease_seconds', 60))->getTimestamp(),
            ], JSON_THROW_ON_ERROR);

            if (file_put_contents($temporary, $payload) === false || ! chmod($temporary, 0600) || ! rename($temporary, $path)) {
                throw new RuntimeException('Unable to replace active tunnel origin.');
            }

            return true;
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function withLock(callable $operation): mixed
    {
        $directory = dirname($this->filePath());
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create tunnel origin directory.');
        }

        $lock = fopen($this->filePath().'.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Unable to open tunnel origin lock.');
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Unable to lock tunnel origin.');
            }

            return $operation();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function filePath(): string
    {
        return $this->path ?? (string) config('access.tunnel_origin_file');
    }
}
