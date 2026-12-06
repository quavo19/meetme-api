<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_returns_a_uuid_user_and_a_scoped_api_token(): void
    {
        $response = $this->postJson('/api/register', ['name' => 'Donald', 'email' => 'Donald@example.test', 'password' => 'password123', 'password_confirmation' => 'password123']);
        $response->assertCreated()->assertJsonMissingPath('user.password')->assertJsonStructure(['user' => ['id', 'name', 'email'], 'token']);
        $this->assertTrue(Str::isUuid($response->json('user.id')));
        $this->assertTrue(Hash::check('password123', User::first()->password));
        $this->assertSame('donald@example.test', User::first()->email);
        $this->withToken($response->json('token'))->getJson('/api/user')->assertOk()->assertJsonPath('name', 'Donald');
    }

    public function test_registration_validation_and_email_uniqueness(): void
    {
        User::factory()->create(['email' => 'donald@example.test']);
        $this->postJson('/api/register', ['name' => 'Donald', 'email' => 'DONALD@example.test', 'password' => 'password123', 'password_confirmation' => 'password123'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson('/api/register', ['name' => '', 'email' => 'bad', 'password' => 'short'])->assertUnprocessable()->assertJsonValidationErrors(['name', 'email', 'password']);
    }

    public function test_login_checks_credentials_and_logout_revokes_only_current_token(): void
    {
        $user = User::factory()->create();
        $other = $user->createToken('other')->plainTextToken;
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnprocessable();
        $response = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password']);
        $response->assertOk();
        $token = $response->json('token');
        $this->withToken($token)->postJson('/api/logout')->assertOk();
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/user')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($other)->getJson('/api/user')->assertOk();
    }

    public function test_browser_login_uses_session_cookies_without_a_bearer_token(): void
    {
        $user = User::factory()->create();
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()->assertJsonMissingPath('token');
        $this->assertAuthenticatedAs($user, 'web');
        $this->getJson('/api/user')->assertOk();
        $this->postJson('/api/logout')->assertOk();
        $this->assertGuest('web');
    }

    public function test_guest_cannot_access_current_user_or_logout(): void
    {
        $this->getJson('/api/user')->assertUnauthorized();
        $this->postJson('/api/logout')->assertUnauthorized();
    }
}
