<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_update_profile(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->putJson('/api/user/profile', [
                'name' => 'Test User',
                'email' => 'newemail@example.com',
                'phone' => '+237699123456',
                'address' => 'Douala, Cameroun',
            ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Profil mis à jour avec succès.',
            ]);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'Test User',
            'email' => 'newemail@example.com',
            'phone' => '+237699123456',
            'address' => 'Douala, Cameroun',
        ]);
    }

    public function test_user_can_update_profile_without_changing_email(): void
    {
        $user = User::factory()->create([
            'email' => 'client@example.com',
        ]);

        $response = $this->actingAs($user)
            ->putJson('/api/user/profile', [
                'name' => 'Updated Name',
                'email' => 'client@example.com',
            ]);

        $response->assertOk();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'Updated Name',
            'email' => 'client@example.com',
        ]);
    }

    public function test_user_cannot_use_an_email_already_owned_by_another_user(): void
    {
        User::factory()->create([
            'email' => 'existing@example.com',
        ]);

        $user = User::factory()->create([
            'email' => 'client@example.com',
        ]);

        $response = $this->actingAs($user)
            ->putJson('/api/user/profile', [
                'email' => 'existing@example.com',
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'email' => 'client@example.com',
        ]);
    }

    public function test_guest_cannot_update_profile(): void
    {
        $response = $this->putJson('/api/user/profile', [
            'name' => 'Test User',
        ]);

        $response->assertUnauthorized();
    }
}
