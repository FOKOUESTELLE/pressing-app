<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_can_login_using_the_api(): void
    {
        $user = User::factory()->create([
            'email' => 'client@example.com',
            'password' => 'password',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'client@example.com',
            'password' => 'password',
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Connexion réussie.',
            ])
            ->assertJsonStructure([
                'data' => [
                    'user' => [
                        'id',
                        'name',
                        'email',
                        'role',
                    ],
                    'token',
                ],
            ]);

        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $user->id,
            'name' => 'pressing-app-token',
        ]);
    }

    public function test_users_cannot_login_with_invalid_password(): void
    {
        User::factory()->create([
            'email' => 'client@example.com',
            'password' => 'password',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'client@example.com',
            'password' => 'wrong-password',
        ]);

        $response->assertUnauthorized()
            ->assertJson([
                'success' => false,
                'message' => 'Email ou mot de passe incorrect.',
            ]);
    }

    public function test_users_can_logout_using_the_api(): void
    {
        $user = User::factory()->create();

        $token = $user->createToken('pressing-app-token')->plainTextToken;

        $response = $this->withToken($token)
            ->postJson('/api/logout');

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Déconnexion réussie.',
            ]);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
