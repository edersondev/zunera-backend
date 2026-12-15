<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Access\ActiveTunnelOriginStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class AccessOriginContractTest extends TestCase
{
    use RefreshDatabase;

    private string $stateFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stateFile = sys_get_temp_dir().'/zunera-contract-'.bin2hex(random_bytes(8)).'.json';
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
    public function the_configured_local_app_url_serves_health_and_authentication_routes(): void
    {
        config()->set('app.url', 'http://zunera.local');

        $this->asLocal('zunera.local')->get('http://zunera.local/up')->assertOk()->assertSee('Application up');
        $this->asLocal('zunera.local')->getJson('http://zunera.local/api/v1/auth/session')->assertUnauthorized();
        $this->asLocal('unknown.local')->get('http://unknown.local/up')->assertStatus(400);
    }

    #[Test]
    public function unknown_and_old_hosts_are_rejected_before_authentication(): void
    {
        $this->asLocal('attacker.example')->getJson('http://attacker.example/api/v1/auth/session')->assertStatus(400);

        app(ActiveTunnelOriginStore::class)->set('https://old.ngrok-free.app');
        app(ActiveTunnelOriginStore::class)->set('https://current.ngrok-free.app');
        $this->asTunnel('old.ngrok-free.app')->getJson('https://old.ngrok-free.app/api/v1/auth/session')->assertStatus(400);
        $this->asTunnel('current.ngrok-free.app')->getJson('https://current.ngrok-free.app/api/v1/auth/session')->assertUnauthorized();
    }

    #[Test]
    public function wrong_origin_or_referer_cannot_reach_a_credentialed_api_route(): void
    {
        $this->asLocal('localhost:8001')->withHeader('Origin', 'https://attacker.example')
            ->postJson('http://localhost:8001/api/v1/auth/login', [])->assertForbidden();

        $this->asLocal('localhost:8001')->withHeader('Origin', '')
            ->withHeader('Referer', 'https://attacker.example/path')
            ->postJson('http://localhost:8001/api/v1/auth/login', [])->assertForbidden();
    }

    #[Test]
    public function forwarded_headers_cannot_change_the_local_request_origin_or_cookie_scope(): void
    {
        $response = $this->asLocal('localhost:8001')
            ->withHeader('Origin', 'http://localhost:8001')
            ->withHeader('X-Forwarded-Host', 'current.ngrok-free.app')
            ->withHeader('X-Forwarded-Proto', 'https')
            ->get('http://localhost:8001/sanctum/csrf-cookie');

        $response->assertNoContent();
        $cookies = $response->headers->getCookies();
        $this->assertNotEmpty($cookies);
        foreach ($cookies as $cookie) {
            $this->assertNull($cookie->getDomain());
            $this->assertFalse($cookie->isSecure());
        }
    }

    #[Test]
    public function public_https_cookies_are_secure_and_host_only(): void
    {
        app(ActiveTunnelOriginStore::class)->set('https://current.ngrok-free.app');
        $response = $this->asTunnel('current.ngrok-free.app')
            ->withHeader('Origin', 'https://current.ngrok-free.app')
            ->get('https://current.ngrok-free.app/sanctum/csrf-cookie');

        $response->assertNoContent();
        $cookies = $response->headers->getCookies();
        $this->assertNotEmpty($cookies);
        foreach ($cookies as $cookie) {
            $this->assertNull($cookie->getDomain());
            $this->assertTrue($cookie->isSecure());
        }
    }

    #[Test]
    public function an_unexpected_stop_expires_public_trust_within_sixty_seconds_and_clear_is_immediate(): void
    {
        $store = app(ActiveTunnelOriginStore::class);
        $store->set('https://current.ngrok-free.app');

        foreach ([0, 1, 19, 20, 39, 40, 58, 59, 60, 61] as $elapsedSeconds) {
            Carbon::setTestNow(Carbon::parse('2026-12-14 12:00:00')->addSeconds($elapsedSeconds));
            $expected = $elapsedSeconds < 60 ? 401 : 400;
            $this->asTunnel('current.ngrok-free.app')
                ->getJson('https://current.ngrok-free.app/api/v1/auth/session')
                ->assertStatus($expected);
            $this->asLocal('localhost:8001')
                ->getJson('http://localhost:8001/api/v1/auth/session')
                ->assertUnauthorized();
        }

        Carbon::setTestNow('2026-12-14 12:02:00');
        $store->set('https://new.ngrok-free.app');
        $this->asTunnel('new.ngrok-free.app')->getJson('https://new.ngrok-free.app/api/v1/auth/session')->assertUnauthorized();
        $store->clear();
        $this->asTunnel('new.ngrok-free.app')->getJson('https://new.ngrok-free.app/api/v1/auth/session')->assertStatus(400);
        $this->asLocal('localhost:8001')->getJson('http://localhost:8001/api/v1/auth/session')->assertUnauthorized();

        for ($stop = 0; $stop < 10; $stop++) {
            $start = Carbon::parse('2026-12-14 12:03:00')->addMinutes($stop * 2);
            Carbon::setTestNow($start);
            $store->set('https://current.ngrok-free.app');

            Carbon::setTestNow($start->copy()->addSeconds(59));
            $this->asTunnel('current.ngrok-free.app')
                ->getJson('https://current.ngrok-free.app/api/v1/auth/session')->assertUnauthorized();

            Carbon::setTestNow($start->copy()->addSeconds(60));
            $this->asTunnel('current.ngrok-free.app')
                ->getJson('https://current.ngrok-free.app/api/v1/auth/session')->assertStatus(400);
            $this->asLocal('localhost:8001')
                ->getJson('http://localhost:8001/api/v1/auth/session')->assertUnauthorized();
        }
    }

    #[Test]
    public function paginator_links_use_the_validated_public_origin_and_ignore_forwarded_host(): void
    {
        app(ActiveTunnelOriginStore::class)->set('https://current.ngrok-free.app');
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->asTunnel('current.ngrok-free.app')
            ->withHeader('Origin', 'https://current.ngrok-free.app')
            ->withHeader('Referer', 'https://current.ngrok-free.app/')
            ->withHeader('X-Forwarded-Host', 'attacker.example')
            ->withHeader('X-Forwarded-Proto', 'http')
            ->getJson('https://current.ngrok-free.app/api/v1/financial-history?per_page=1');

        $response->assertOk();
        $this->assertStringStartsWith('https://current.ngrok-free.app/', $response->json('links.first'));
        $this->assertStringNotContainsString('attacker.example', (string) $response->getContent());
        $this->assertStringNotContainsString('localhost', (string) $response->getContent());
    }

    private function asLocal(string $host): self
    {
        return $this->withServerVariables([
            'HTTP_HOST' => $host,
            'SERVER_PORT' => str_contains($host, ':') ? (int) substr($host, strrpos($host, ':') + 1) : 80,
            'ACCESS_LISTENER' => 'local',
        ]);
    }

    private function asTunnel(string $host): self
    {
        return $this->withServerVariables([
            'HTTP_HOST' => $host,
            'SERVER_PORT' => 443,
            'HTTPS' => 'on',
            'ACCESS_LISTENER' => 'tunnel',
        ]);
    }
}
