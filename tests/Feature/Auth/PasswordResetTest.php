<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_password_link_can_be_requested(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $response = $this->postJson('/api/forgot-password', [
            'email' => $user->email,
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->postJson('/api/forgot-password', [
            'email' => $user->email,
        ])->assertOk();

        Notification::assertSentTo(
            $user,
            ResetPassword::class,
            function ($notification) use ($user) {
                $response = $this->postJson('/api/reset-password', [
                    'token' => $notification->token,
                    'email' => $user->email,
                    'password' => 'nouveauMotDePasse123',
                    'password_confirmation' => 'nouveauMotDePasse123',
                ]);

                $response->assertOk()
                    ->assertJson([
                        'success' => true,
                        'message' => 'Votre mot de passe a été réinitialisé avec succès.',
                    ]);

                $this->assertTrue(
                    Hash::check('nouveauMotDePasse123', $user->fresh()->password)
                );

                return true;
            }
        );
    }

    public function test_password_cannot_be_reset_with_invalid_token(): void
    {
        $user = User::factory()->create();

        $response = $this->postJson('/api/reset-password', [
            'token' => 'jeton-invalide',
            'email' => $user->email,
            'password' => 'nouveauMotDePasse123',
            'password_confirmation' => 'nouveauMotDePasse123',
        ]);

        $response->assertUnprocessable()
            ->assertJson([
                'success' => false,
                'message' => 'Le lien de réinitialisation est invalide ou a expiré.',
            ]);
    }
}
