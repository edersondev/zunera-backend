<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Services\Access\ActiveTunnelOriginStore;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class TunnelOriginCommandsTest extends TestCase
{
    private string $stateFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stateFile = sys_get_temp_dir().'/zunera-command-'.bin2hex(random_bytes(8)).'.json';
        config()->set('access.tunnel_origin_file', $this->stateFile);
        Carbon::setTestNow('2026-12-14 12:00:00');
    }

    protected function tearDown(): void
    {
        @unlink($this->stateFile);
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function an_operator_can_set_renew_and_clear_the_active_origin(): void
    {
        $this->artisan('access:tunnel:set', ['origin' => 'https://current.ngrok-free.app'])->assertExitCode(0);
        $this->assertSame('https://current.ngrok-free.app', app(ActiveTunnelOriginStore::class)->current());

        Carbon::setTestNow('2026-12-14 12:00:40');
        $this->artisan('access:tunnel:renew', ['origin' => 'https://current.ngrok-free.app'])->assertExitCode(0);
        Carbon::setTestNow('2026-12-14 12:01:00');
        $this->assertSame('https://current.ngrok-free.app', app(ActiveTunnelOriginStore::class)->current());

        $this->artisan('access:tunnel:clear')->assertExitCode(0);
        $this->assertNull(app(ActiveTunnelOriginStore::class)->current());
        $this->getJson('/api/v1/auth/session')->assertUnauthorized();
    }

    #[Test]
    public function malformed_and_stale_origins_are_rejected(): void
    {
        $this->artisan('access:tunnel:set', ['origin' => 'http://insecure.example'])->assertExitCode(1);
        $this->assertNull(app(ActiveTunnelOriginStore::class)->current());

        $this->artisan('access:tunnel:set', ['origin' => 'https://current.ngrok-free.app'])->assertExitCode(0);
        $this->artisan('access:tunnel:renew', ['origin' => 'https://old.ngrok-free.app'])->assertExitCode(1);
        $this->assertSame('https://current.ngrok-free.app', app(ActiveTunnelOriginStore::class)->current());
    }

    #[Test]
    public function an_old_launcher_cannot_clear_a_replacement_origin(): void
    {
        $store = app(ActiveTunnelOriginStore::class);
        $this->artisan('access:tunnel:set', ['origin' => 'https://old.ngrok-free.app'])->assertExitCode(0);
        $this->artisan('access:tunnel:set', ['origin' => 'https://new.ngrok-free.app'])->assertExitCode(0);

        $this->artisan('access:tunnel:clear', ['origin' => 'https://old.ngrok-free.app'])->assertExitCode(0);
        $this->assertSame('https://new.ngrok-free.app', $store->current());

        $this->artisan('access:tunnel:clear', ['origin' => 'https://new.ngrok-free.app'])->assertExitCode(0);
        $this->assertNull($store->current());
    }
}
