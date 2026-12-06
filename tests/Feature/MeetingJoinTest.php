<?php

namespace Tests\Feature;

use App\Models\Meeting;
use App\Models\User;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MeetingJoinTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.livekit', ['url' => 'wss://meetme.example.test', 'key' => 'test-api-key', 'secret' => str_repeat('test-secret-', 4)]);
    }

    public function test_guest_gets_a_signed_room_token_and_a_nullable_user_record(): void
    {
        $meeting = Meeting::factory()->create();
        $response = $this->postJson("/api/meetings/{$meeting->code}/join", ['name' => 'Donald']);
        $response->assertOk()->assertJsonPath('url', 'wss://meetme.example.test')->assertJsonPath('room', $meeting->code)
            ->assertJsonPath('participant.user_id', null)->assertJsonPath('is_host', false)->assertJsonMissingPath('participant.access_token_hash');
        $claims = JWT::decode($response->json('token'), new Key(config('services.livekit.secret'), 'HS256'));
        $this->assertSame('Donald', $claims->name);
        $this->assertSame($response->json('participant.identity'), $claims->sub);
        $this->assertTrue(Str::isUuid($claims->sub));
        $this->assertSame($meeting->code, $claims->video->room);
        $this->assertTrue($claims->video->roomJoin);
        $this->assertTrue($claims->video->canPublish);
        $this->assertTrue($claims->video->canSubscribe);
        $this->assertTrue($claims->video->canPublishData);
        $this->assertEqualsWithDelta(time() + 600, $claims->exp, 5);
        $this->assertDatabaseHas('meeting_participants', ['id' => $response->json('participant.id'), 'user_id' => null, 'joined_at' => null, 'access_token_hash' => hash('sha256', $response->json('participant_token'))]);
    }

    public function test_authenticated_host_can_join_without_supplying_a_name(): void
    {
        $user = User::factory()->create();
        $meeting = Meeting::factory()->for($user, 'host')->create();
        Sanctum::actingAs($user);
        $this->postJson("/api/meetings/{$meeting->code}/join")->assertOk()->assertJsonPath('participant.user_id', $user->id)->assertJsonPath('participant.display_name', $user->name)->assertJsonPath('is_host', true);
    }

    public function test_guest_name_is_required_and_ended_and_missing_meetings_cannot_be_joined(): void
    {
        $meeting = Meeting::factory()->create();
        $this->postJson("/api/meetings/{$meeting->code}/join", ['name' => ' '])->assertUnprocessable();
        $this->postJson("/api/meetings/{$meeting->code}/join", ['name' => str_repeat('a', 81)])->assertUnprocessable();
        $meeting->update(['status' => 'ended', 'ended_at' => now()]);
        $this->postJson("/api/meetings/{$meeting->code}/join", ['name' => 'Donald'])->assertGone();
        $this->postJson('/api/meetings/xxx-xxx-xxx/join', ['name' => 'Donald'])->assertNotFound();
        $this->assertDatabaseCount('meeting_participants', 0);
    }

    public function test_missing_configuration_cannot_create_a_participant(): void
    {
        $meeting = Meeting::factory()->create();
        config()->set('services.livekit.secret', null);
        $this->postJson("/api/meetings/{$meeting->code}/join", ['name' => 'Donald'])->assertStatus(503);
        $this->assertDatabaseCount('meeting_participants', 0);
    }

    public function test_guest_join_works_in_production_and_is_rate_limited(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $meeting = Meeting::factory()->create();
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postJson("/api/meetings/{$meeting->code}/join", ['name' => 'Donald'])->assertOk();
        }
        $this->postJson("/api/meetings/{$meeting->code}/join", ['name' => 'Donald'])->assertTooManyRequests();
    }

    public function test_viewing_meetings_does_not_consume_join_or_registration_limits(): void
    {
        $meeting = Meeting::factory()->create();
        for ($attempt = 0; $attempt < 12; $attempt++) {
            $this->getJson("/api/meetings/{$meeting->code}")->assertOk();
        }
        $this->postJson("/api/meetings/{$meeting->code}/join", ['name' => 'Donald'])->assertOk();
        $this->postJson('/api/register', [
            'name' => 'Donald', 'email' => 'donald@example.test',
            'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertCreated();
    }

    public function test_invalid_bearer_tokens_cannot_silently_join_as_guests(): void
    {
        $meeting = Meeting::factory()->create();
        $this->withToken('invalid')->postJson("/api/meetings/{$meeting->code}/join", ['name' => 'Donald'])->assertUnauthorized();
        $this->assertDatabaseCount('meeting_participants', 0);
    }

    public function test_joining_with_the_creators_name_does_not_grant_host_permissions(): void
    {
        $meeting = Meeting::factory()->create();
        $this->postJson("/api/meetings/{$meeting->code}/join", ['name' => $meeting->host->name, 'is_host' => true])
            ->assertOk()->assertJsonPath('is_host', false)->assertJsonPath('participant.user_id', null);
        $attendee = User::factory()->create(['name' => $meeting->host->name]);
        Sanctum::actingAs($attendee);
        $this->postJson("/api/meetings/{$meeting->code}/join", ['is_host' => true])
            ->assertOk()->assertJsonPath('is_host', false)->assertJsonPath('participant.user_id', $attendee->id);
    }
}
