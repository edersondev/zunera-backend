<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\Auth\AccountActivationNotification;
use App\Services\Access\ActiveTunnelOriginStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

final class QueuedAuthOriginTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function overlapping_local_and_public_mail_jobs_keep_the_right_origin_through_rotation(): void
    {
        Notification::fake();
        $stateFile = sys_get_temp_dir().'/zunera-queued-mail-'.bin2hex(random_bytes(8)).'.json';
        config()->set('access.tunnel_origin_file', $stateFile);

        try {
            app(ActiveTunnelOriginStore::class)->set('https://first.ngrok-free.app');
            $this->withHeader('Origin', 'http://localhost:5173')
                ->postJson('/api/v1/auth/register', $this->registration('local-queued@example.com'))
                ->assertCreated();
            $this->withServerVariables(['ACCESS_LISTENER' => 'tunnel'])
                ->withHeader('Origin', 'https://first.ngrok-free.app')
                ->withHeader('Referer', 'https://first.ngrok-free.app/')
                ->postJson('https://first.ngrok-free.app/api/v1/auth/register', $this->registration('public-queued@example.com'))
                ->assertCreated();

            $localUser = User::query()->where('email', 'local-queued@example.com')->firstOrFail();
            $publicUser = User::query()->where('email', 'public-queued@example.com')->firstOrFail();
            $localJob = unserialize(serialize(Notification::sent($localUser, AccountActivationNotification::class)->last()));
            $publicJob = unserialize(serialize(Notification::sent($publicUser, AccountActivationNotification::class)->last()));

            $oldDeliveredUrl = $publicJob->toMail($publicUser)->actionUrl;
            app(ActiveTunnelOriginStore::class)->set('https://second.ngrok-free.app');

            $this->assertStringStartsWith('http://localhost:5173/activate-account?', $localJob->toMail($localUser)->actionUrl);
            $this->assertStringStartsWith('https://second.ngrok-free.app/activate-account?', $publicJob->toMail($publicUser)->actionUrl);
            $this->assertStringStartsWith('https://first.ngrok-free.app/activate-account?', $oldDeliveredUrl);

            $this->withServerVariables(['ACCESS_LISTENER' => 'tunnel'])
                ->getJson('https://first.ngrok-free.app/api/v1/auth/session')->assertStatus(400);
            $this->withHeader('Origin', 'https://second.ngrok-free.app')
                ->withHeader('Referer', 'https://second.ngrok-free.app/')
                ->postJson('https://second.ngrok-free.app/api/v1/auth/activation/resend', ['email' => $publicUser->email])
                ->assertAccepted();
            $freshJob = Notification::sent($publicUser, AccountActivationNotification::class)->last();
            $this->assertStringStartsWith('https://second.ngrok-free.app/activate-account?', $freshJob->toMail($publicUser)->actionUrl);
            $this->assertNotSame($oldDeliveredUrl, $freshJob->toMail($publicUser)->actionUrl);

            app(ActiveTunnelOriginStore::class)->clear();
            $this->assertStringStartsWith('http://localhost:5173/activate-account?', $localJob->toMail($localUser)->actionUrl);
            $this->expectException(RuntimeException::class);
            $publicJob->toMail($publicUser);
        } finally {
            @unlink($stateFile);
        }
    }

    /** @return array{name: string, email: string, password: string, password_confirmation: string} */
    private function registration(string $email): array
    {
        return [
            'name' => 'Queue Person',
            'email' => $email,
            'password' => 'correct horse battery staple',
            'password_confirmation' => 'correct horse battery staple',
        ];
    }
}
