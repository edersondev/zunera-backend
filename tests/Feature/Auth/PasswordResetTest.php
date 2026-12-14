<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Access\ActiveTunnelOriginStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_resets_password_with_valid_token(): void
    {
        $user = User::factory()->create([
            'email' => 'person@example.com',
            'password' => Hash::make('old correct battery staple'),
        ]);
        $token = Password::createToken($user);

        $this->withHeader('Accept-Language', 'pt-BR')->postJson('/api/v1/auth/password/reset', [
            'email' => 'person@example.com',
            'token' => $token,
            'password' => 'new correct battery staple',
            'password_confirmation' => 'new correct battery staple',
        ])->assertOk()
            ->assertJsonPath('message', 'Senha alterada. Você já pode entrar com sua nova senha.');

        $this->assertTrue(Hash::check('new correct battery staple', $user->fresh()->password));
    }

    #[Test]
    public function it_returns_stable_invalid_recovery_code(): void
    {
        User::factory()->create(['email' => 'person@example.com']);

        $this->postJson('/api/v1/auth/password/reset', [
            'email' => 'person@example.com',
            'token' => 'not-a-token',
            'password' => 'new correct battery staple',
            'password_confirmation' => 'new correct battery staple',
        ])->assertUnprocessable()
            ->assertJsonPath('code', 'recovery_link_invalid');
    }

    #[Test]
    public function a_public_reset_uses_the_current_host_and_keeps_one_use_token_rules(): void
    {
        $stateFile = sys_get_temp_dir().'/zunera-reset-'.bin2hex(random_bytes(8)).'.json';
        config()->set('access.tunnel_origin_file', $stateFile);

        try {
            $user = User::factory()->create(['email' => 'public-reset@example.com']);
            $token = Password::createToken($user);
            app(ActiveTunnelOriginStore::class)->set('https://first.ngrok-free.app');
            app(ActiveTunnelOriginStore::class)->set('https://second.ngrok-free.app');
            $payload = [
                'email' => $user->email,
                'token' => $token,
                'password' => 'new correct battery staple',
                'password_confirmation' => 'new correct battery staple',
            ];

            $this->withServerVariables(['ACCESS_LISTENER' => 'tunnel'])
                ->withHeader('Origin', 'https://first.ngrok-free.app')
                ->postJson('https://first.ngrok-free.app/api/v1/auth/password/reset', $payload)
                ->assertStatus(400);
            $this->withHeader('Origin', 'https://second.ngrok-free.app')
                ->postJson('https://second.ngrok-free.app/api/v1/auth/password/reset', $payload)
                ->assertOk();
            $this->withHeader('Origin', 'https://second.ngrok-free.app')
                ->postJson('https://second.ngrok-free.app/api/v1/auth/password/reset', $payload)
                ->assertUnprocessable()->assertJsonPath('code', 'recovery_link_invalid');
        } finally {
            @unlink($stateFile);
        }
    }
}
