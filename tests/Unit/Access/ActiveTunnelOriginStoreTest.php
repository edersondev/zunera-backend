<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Services\Access\ActiveTunnelOriginStore;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ActiveTunnelOriginStoreTest extends TestCase
{
    private string $stateFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stateFile = sys_get_temp_dir().'/zunera-origin-'.bin2hex(random_bytes(8)).'.json';
        Carbon::setTestNow('2026-12-14 12:00:00');
    }

    protected function tearDown(): void
    {
        @unlink($this->stateFile);
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function it_replaces_the_origin_atomically_and_expires_after_sixty_seconds(): void
    {
        $store = new ActiveTunnelOriginStore($this->stateFile);
        $this->assertNull($store->current());

        $store->set('https://first.ngrok-free.app');
        $this->assertSame('https://first.ngrok-free.app', $store->current());
        $this->assertSame('https://first.ngrok-free.app', json_decode((string) file_get_contents($this->stateFile), true)['origin']);

        $store->set('https://second.ngrok-free.app');
        $this->assertSame('https://second.ngrok-free.app', $store->current());

        Carbon::setTestNow('2026-12-14 12:00:59');
        $this->assertSame('https://second.ngrok-free.app', $store->current());
        Carbon::setTestNow('2026-12-14 12:01:00');
        $this->assertNull($store->current());
    }

    #[Test]
    public function it_renews_only_the_exact_current_origin_and_clears_immediately(): void
    {
        $store = new ActiveTunnelOriginStore($this->stateFile);
        $store->set('https://current.ngrok-free.app');

        Carbon::setTestNow('2026-12-14 12:00:40');
        $this->assertFalse($store->renew('https://old.ngrok-free.app'));
        $this->assertTrue($store->renew('https://current.ngrok-free.app'));

        Carbon::setTestNow('2026-12-14 12:01:00');
        $this->assertSame('https://current.ngrok-free.app', $store->current());
        $store->clear();
        $this->assertNull($store->current());
        $this->assertFalse($store->renew('https://current.ngrok-free.app'));
    }

    #[Test]
    public function it_rejects_non_public_or_non_bare_https_origins(): void
    {
        $store = new ActiveTunnelOriginStore($this->stateFile);

        foreach (['http://example.com', 'https://localhost', 'https://127.0.0.1', 'https://example.com:8443', 'https://user@example.com', 'https://*.example.com', 'https://example.com/path', 'https://example.com?x=1', 'https://example.com#part', 'https://example.com/'] as $origin) {
            try {
                $store->set($origin);
                $this->fail("Accepted invalid origin: {$origin}");
            } catch (InvalidArgumentException) {
                $this->assertNull($store->current());
            }
        }
    }
}
