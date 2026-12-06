<?php

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\MeetingParticipant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MeetingChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_chat_is_saved_and_retries_do_not_duplicate_messages(): void
    {
        $meeting = Meeting::factory()->create();
        $secret = bin2hex(random_bytes(32));
        $participant = MeetingParticipant::factory()->for($meeting)->create(['display_name' => 'Donald', 'access_token_hash' => hash('sha256', $secret)]);
        $data = ['body' => 'Hello everyone', 'client_id' => (string) Str::uuid()];
        $response = $this->withHeader('X-Participant-Token', $secret)->postJson("/api/meetings/{$meeting->code}/messages", $data);
        $response->assertCreated()->assertJsonPath('message.name', 'Donald')->assertJsonPath('message.participant_id', $participant->id);
        $this->assertTrue(Str::isUuid($response->json('message.id')));
        $this->postJson("/api/meetings/{$meeting->code}/messages", $data)->assertOk()->assertJsonPath('message.id', $response->json('message.id'));
        $this->assertDatabaseCount('chat_messages', 1);
        $this->getJson("/api/meetings/{$meeting->code}/messages")->assertOk()->assertJsonPath('data.0.body', 'Hello everyone');
    }

    public function test_chat_rejects_outsiders_cross_room_credentials_and_expired_tokens(): void
    {
        $meeting = Meeting::factory()->create();
        $other = Meeting::factory()->create();
        $secret = bin2hex(random_bytes(32));
        $participant = MeetingParticipant::factory()->for($meeting)->create(['access_token_hash' => hash('sha256', $secret)]);
        $this->getJson("/api/meetings/{$meeting->code}/messages")->assertForbidden();
        $this->withHeader('X-Participant-Token', $secret)->getJson("/api/meetings/{$other->code}/messages")->assertForbidden();
        $participant->update(['access_token_expires_at' => now()->subMinute()]);
        $this->getJson("/api/meetings/{$meeting->code}/messages")->assertForbidden();
    }

    public function test_ended_meetings_departed_participants_and_invalid_messages_are_rejected(): void
    {
        $meeting = Meeting::factory()->create();
        $secret = bin2hex(random_bytes(32));
        $participant = MeetingParticipant::factory()->for($meeting)->create(['access_token_hash' => hash('sha256', $secret)]);
        $this->withHeader('X-Participant-Token', $secret)->postJson("/api/meetings/{$meeting->code}/messages", ['body' => ' ', 'client_id' => 'bad'])->assertUnprocessable();
        $this->postJson("/api/meetings/{$meeting->code}/messages", ['body' => str_repeat('a', 2001), 'client_id' => (string) Str::uuid()])->assertUnprocessable();
        $participant->update(['left_at' => now()]);
        $data = ['body' => 'Hello', 'client_id' => (string) Str::uuid()];
        $this->postJson("/api/meetings/{$meeting->code}/messages", $data)->assertForbidden();
        $meeting->update(['status' => 'ended', 'ended_at' => now()]);
        $this->postJson("/api/meetings/{$meeting->code}/messages", $data)->assertGone();
    }

    public function test_history_is_available_to_host_and_registered_attendees_but_not_other_users(): void
    {
        $meeting = Meeting::factory()->create();
        $user = User::factory()->create();
        $participant = MeetingParticipant::factory()->for($meeting)->create(['user_id' => $user->id]);
        ChatMessage::factory()->create(['meeting_id' => $meeting->id, 'participant_id' => $participant->id]);
        Sanctum::actingAs($meeting->host);
        $this->getJson("/api/meetings/{$meeting->code}/messages")->assertOk()->assertJsonCount(1, 'data');
        Sanctum::actingAs($user);
        $this->getJson("/api/meetings/{$meeting->code}/messages")->assertOk();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/meetings/{$meeting->code}/messages")->assertForbidden();
    }
}
