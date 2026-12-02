<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_can_be_updated(): void
    {
        $user = User::factory()->create([
            'password' => 'password',
        ]);

        $response = $this->actingAs($user)
            ->putJson('/api/user/change-password', [
                'current_password' => 'password',
                'password' => 'new-password123',
                'password_confirmation' => 'new-password123',
            ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Votre mot de passe a été modifié avec succès.',
            ]);

        $this->assertTrue(
            Hash::check('new-password123', $user->fresh()->password)
        );
    }

    public function test_incorrect_current_password_is_rejected(): void
    {
        $user = User::factory()->create([
            'password' => 'password',
        ]);

        $response = $this->actingAs($user)
            ->putJson('/api/user/change-password', [
                'current_password' => 'wrong-password',
                'password' => 'new-password123',
                'password_confirmation' => 'new-password123',
            ]);

        $response->assertUnprocessable()
            ->assertJson([
                'success' => false,
                'message' => 'Votre mot de passe actuel est incorrect.',
            ]);

        $this->assertTrue(
            Hash::check('password', $user->fresh()->password)
        );
    }

    public function test_password_confirmation_must_match(): void
    {
        $user = User::factory()->create([
            'password' => 'password',
        ]);

        $response = $this->actingAs($user)
            ->putJson('/api/user/change-password', [
                'current_password' => 'password',
                'password' => 'new-password123',
                'password_confirmation' => 'different-password',
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_guest_cannot_change_password(): void
    {
        $response = $this->putJson('/api/user/change-password', [
            'current_password' => 'password',
            'password' => 'new-password123',
            'password_confirmation' => 'new-password123',
        ]);

        $response->assertUnauthorized();
    }
}
