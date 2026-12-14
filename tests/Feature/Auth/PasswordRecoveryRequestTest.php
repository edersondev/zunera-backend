<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\Auth\ResetPasswordNotification;
use App\Services\Access\ActiveTunnelOriginStore;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

final class PasswordRecoveryRequestTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_returns_neutral_feedback_for_known_and_unknown_email(): void
    {
        Notification::fake();
        User::factory()->create(['email' => 'person@example.com']);

        $known = $this->postJson('/api/v1/auth/password/recovery', ['email' => 'person@example.com']);
        $unknown = $this->postJson('/api/v1/auth/password/recovery', ['email' => 'unknown@example.com']);

        $known->assertAccepted();
        $unknown->assertAccepted();
        $this->assertSame($known->json('message'), $unknown->json('message'));
    }

    #[Test]
    public function queued_recovery_links_use_request_context_and_preserve_broker_event(): void
    {
        $local = User::factory()->create(['email' => 'local-recovery@example.com']);
        $public = User::factory()->create(['email' => 'public-recovery@example.com']);
        Notification::fake();
        Event::fake([PasswordResetLinkSent::class]);
        $stateFile = sys_get_temp_dir().'/zunera-recovery-'.bin2hex(random_bytes(8)).'.json';
        config()->set('access.tunnel_origin_file', $stateFile);

        try {
            $this->withHeader('Origin', 'http://localhost:5173')
                ->postJson('/api/v1/auth/password/recovery', ['email' => $local->email])->assertAccepted();
            $localNotification = Notification::sent($local, ResetPasswordNotification::class)->last();

            app(ActiveTunnelOriginStore::class)->set('https://first.ngrok-free.app');
            $this->withServerVariables(['ACCESS_LISTENER' => 'tunnel'])
                ->withHeader('Origin', 'https://first.ngrok-free.app')
                ->withHeader('Referer', 'https://first.ngrok-free.app/')
                ->postJson('https://first.ngrok-free.app/api/v1/auth/password/recovery', ['email' => $public->email])
                ->assertAccepted();
            $publicNotification = Notification::sent($public, ResetPasswordNotification::class)->last();

            app(ActiveTunnelOriginStore::class)->set('https://second.ngrok-free.app');
            $this->assertStringStartsWith('http://localhost:5173/reset-password?', $localNotification->toMail($local)->actionUrl);
            $this->assertStringStartsWith('https://second.ngrok-free.app/reset-password?', $publicNotification->toMail($public)->actionUrl);
            Event::assertDispatchedTimes(PasswordResetLinkSent::class, 2);
        } finally {
            @unlink($stateFile);
        }
    }

    #[Test]
    public function a_queued_public_recovery_link_does_not_fall_back_after_lease_expiry(): void
    {
        $user = User::factory()->create(['email' => 'expiring-recovery@example.com']);
        Notification::fake();
        $stateFile = sys_get_temp_dir().'/zunera-expiring-recovery-'.bin2hex(random_bytes(8)).'.json';
        config()->set('access.tunnel_origin_file', $stateFile);

        try {
            app(ActiveTunnelOriginStore::class)->set('https://first.ngrok-free.app');
            $this->withServerVariables(['ACCESS_LISTENER' => 'tunnel'])
                ->withHeader('Origin', 'https://first.ngrok-free.app')
                ->postJson('https://first.ngrok-free.app/api/v1/auth/password/recovery', ['email' => $user->email])
                ->assertAccepted();
            $notification = Notification::sent($user, ResetPasswordNotification::class)->last();

            $this->travel(61)->seconds();
            $this->expectException(RuntimeException::class);
            $notification->toMail($user);
        } finally {
            @unlink($stateFile);
        }
    }
}
