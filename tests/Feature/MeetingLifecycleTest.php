<?php

namespace Tests\Feature;

use App\Jobs\DeleteLiveKitRoom;
use App\Models\Meeting;
use App\Models\MeetingParticipant;
use App\Models\User;
use App\Services\LiveKitService;
use App\Services\MeetingCodeGenerator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MeetingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_authenticated_users_can_create_or_list_meetings(): void
    {
        $this->postJson('/api/meetings', ['title' => 'Team meeting'])->assertUnauthorized();
        $this->getJson('/api/meetings')->assertUnauthorized();
    }

    public function test_create_uses_uuid_and_secure_code_and_nullable_title(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $response = $this->postJson('/api/meetings');
        $response->assertCreated()->assertJsonPath('meeting.host_id', $user->id)->assertJsonPath('meeting.status', 'waiting')->assertJsonPath('meeting.title', null);
        $this->assertTrue(Str::isUuid($response->json('meeting.id')));
        $this->assertMatchesRegularExpression('/^[a-z]{3}-[a-z]{3}-[a-z]{3}$/', $response->json('meeting.code'));
        $this->postJson('/api/meetings', ['title' => str_repeat('a', 101)])->assertUnprocessable();
    }

    public function test_collision_is_retried_and_the_database_enforces_uniqueness(): void
    {
        $meeting = Meeting::factory()->create(['code' => 'abc-def-ghi']);
        Sanctum::actingAs($meeting->host);
        $this->mock(MeetingCodeGenerator::class, function ($mock): void {
            $mock->shouldReceive('generate')->twice()->andReturn('abc-def-ghi', 'jkl-mno-pqr');
        });
        $this->postJson('/api/meetings')->assertCreated()->assertJsonPath('meeting.code', 'jkl-mno-pqr');
        $this->expectException(UniqueConstraintViolationException::class);
        $meeting->replicate()->save();
    }

    public function test_public_validation_and_history_only_return_relevant_meetings(): void
    {
        $user = User::factory()->create();
        $hosted = Meeting::factory()->for($user, 'host')->create();
        $attended = Meeting::factory()->create();
        MeetingParticipant::factory()->for($attended)->create(['user_id' => $user->id]);
        Meeting::factory()->create();
        $this->getJson("/api/meetings/{$hosted->code}")->assertOk()->assertJsonPath('joinable', true);
        Sanctum::actingAs($user);
        $this->getJson('/api/meetings')->assertOk()->assertJsonCount(2, 'data')->assertJsonFragment(['code' => $hosted->code])->assertJsonFragment(['code' => $attended->code]);
    }

    public function test_only_host_can_end_and_ending_disconnects_the_room(): void
    {
        $meeting = Meeting::factory()->create();
        $participant = MeetingParticipant::factory()->for($meeting)->create(['joined_at' => now()]);
        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/meetings/{$meeting->code}/end")->assertForbidden();
        $this->mock(LiveKitService::class)->shouldReceive('deleteRoom')->twice()->with($meeting->code);
        Sanctum::actingAs($meeting->host);
        $this->postJson("/api/meetings/{$meeting->code}/end")->assertOk()->assertJsonPath('meeting.status', 'ended');
        $this->assertNotNull($participant->fresh()->left_at);
        $this->postJson("/api/meetings/{$meeting->code}/end")->assertOk();
    }

    public function test_room_cleanup_is_queued_for_retry_if_livekit_is_temporarily_unavailable(): void
    {
        Queue::fake();
        $meeting = Meeting::factory()->create();
        Sanctum::actingAs($meeting->host);
        $this->mock(LiveKitService::class)->shouldReceive('deleteRoom')->andThrow(new \RuntimeException('Unavailable'));
        $this->postJson("/api/meetings/{$meeting->code}/end")->assertStatus(202)->assertJsonPath('meeting.status', 'ended');
        Queue::assertPushed(DeleteLiveKitRoom::class);
    }

    public function test_a_guest_cannot_end_a_meeting_with_a_participant_credential_or_forged_host_fields(): void
    {
        $meeting = Meeting::factory()->create();
        $secret = bin2hex(random_bytes(32));
        MeetingParticipant::factory()->for($meeting)->create(['access_token_hash' => hash('sha256', $secret)]);
        $this->mock(LiveKitService::class)->shouldNotReceive('deleteRoom');
        $this->withHeader('X-Participant-Token', $secret)->postJson("/api/meetings/{$meeting->code}/end", [
            'host_id' => $meeting->host_id, 'user_id' => $meeting->host_id, 'is_host' => true,
        ])->assertUnauthorized();
        $this->assertSame('waiting', $meeting->fresh()->status);
        $this->assertNull($meeting->fresh()->ended_at);
    }

    public function test_a_registered_attendee_with_the_creators_name_cannot_end_the_meeting(): void
    {
        $meeting = Meeting::factory()->create();
        $attendee = User::factory()->create(['name' => $meeting->host->name]);
        $participant = MeetingParticipant::factory()->for($meeting)->create(['user_id' => $attendee->id, 'joined_at' => now()]);
        $this->mock(LiveKitService::class)->shouldNotReceive('deleteRoom');
        Sanctum::actingAs($attendee);
        $this->postJson("/api/meetings/{$meeting->code}/end", [
            'host_id' => $meeting->host_id, 'is_host' => true,
        ])->assertForbidden()->assertJsonPath('message', 'Only the meeting creator can end this meeting.');
        $this->assertSame('waiting', $meeting->fresh()->status);
        $this->assertNull($participant->fresh()->left_at);
    }
}
