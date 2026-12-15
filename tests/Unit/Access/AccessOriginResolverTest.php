<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Services\Access\AccessOriginResolver;
use App\Services\Access\ActiveTunnelOriginStore;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class AccessOriginResolverTest extends TestCase
{
    private string $stateFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stateFile = sys_get_temp_dir().'/zunera-resolver-'.bin2hex(random_bytes(8)).'.json';
        Carbon::setTestNow('2026-12-14 12:00:00');
    }

    protected function tearDown(): void
    {
        @unlink($this->stateFile);
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function it_accepts_only_approved_local_hosts_on_the_local_listener(): void
    {
        $resolver = $this->resolver();

        foreach (['http://localhost:8001', 'http://localhost:5173'] as $origin) {
            $context = $resolver->resolve($this->request($origin, 'local'));
            $this->assertNotNull($context);
            $this->assertSame('local', $context->mode);
            $this->assertSame($origin, $context->origin);
            $this->assertFalse($context->secure);
        }

        $this->assertNull($resolver->resolve($this->request('http://evil.test', 'local')));
        $this->assertNull($resolver->resolve($this->request('https://localhost:8001', 'local')));
        $this->assertNull($resolver->resolve($this->request('http://localhost:8001', 'tunnel')));
    }

    #[Test]
    public function it_requires_the_exact_active_public_host_and_tunnel_listener(): void
    {
        $store = new ActiveTunnelOriginStore($this->stateFile);
        $store->set('https://current.ngrok-free.app');
        $resolver = new AccessOriginResolver($store);

        $context = $resolver->resolve($this->request('https://current.ngrok-free.app', 'tunnel'));
        $this->assertNotNull($context);
        $this->assertSame('external', $context->mode);
        $this->assertTrue($context->secure);

        $this->assertNull($resolver->resolve($this->request('https://current.ngrok-free.app', 'local')));
        $this->assertNull($resolver->resolve($this->request('https://old.ngrok-free.app', 'tunnel')));
        Carbon::setTestNow('2026-12-14 12:01:00');
        $this->assertNull($resolver->resolve($this->request('https://current.ngrok-free.app', 'tunnel')));
    }

    #[Test]
    public function it_rejects_mismatched_origin_or_referer_and_ignores_forwarded_headers(): void
    {
        $resolver = $this->resolver();
        $request = $this->request('http://localhost:8001', 'local');
        $request->headers->set('Origin', 'https://attacker.example');
        $this->assertNull($resolver->resolve($request));

        $request = $this->request('http://localhost:8001', 'local');
        $request->headers->set('Referer', 'https://attacker.example/page');
        $this->assertNull($resolver->resolve($request));

        $request = $this->request('http://localhost:8001', 'local');
        $request->headers->set('X-Forwarded-Host', 'current.ngrok-free.app');
        $request->headers->set('X-Forwarded-Proto', 'https');
        $this->assertSame('http://localhost:8001', $resolver->resolve($request)?->origin);
    }

    private function resolver(): AccessOriginResolver
    {
        return new AccessOriginResolver(new ActiveTunnelOriginStore($this->stateFile));
    }

    private function request(string $origin, string $listener): Request
    {
        $request = Request::create($origin.'/api/v1/auth/session');
        $request->server->set('ACCESS_LISTENER', $listener);

        return $request;
    }
}
