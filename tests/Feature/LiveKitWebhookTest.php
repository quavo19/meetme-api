<?php

namespace Tests\Feature;

use App\Jobs\DeleteLiveKitRoom;
use App\Models\Meeting;
use App\Models\MeetingParticipant;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LiveKitWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.livekit', ['url' => 'wss://meetme.example.test', 'key' => 'test-api-key', 'secret' => str_repeat('test-secret-', 4)]);
    }

    private function deliver(array $event, ?string $bodyOverride = null): TestResponse
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $authorization = JWT::encode([
            'iss' => config('services.livekit.key'),
            'nbf' => time() - 5,
            'exp' => time() + 60,
            'sha256' => base64_encode(hash('sha256', $body, true)),
        ], config('services.livekit.secret'), 'HS256');

        return $this->call('POST', '/api/webhooks/livekit', [], [], [], ['CONTENT_TYPE' => 'application/webhook+json', 'HTTP_AUTHORIZATION' => $authorization, 'HTTP_ACCEPT' => 'application/json'], $bodyOverride ?? $body);
    }

    private function event(Meeting $meeting, string $type, ?string $identity = null): array
    {
        return ['id' => 'EV_'.Str::uuid(), 'event' => $type, 'createdAt' => time(), 'room' => ['name' => $meeting->code, 'sid' => 'RM_test'], ...($identity ? ['participant' => ['identity' => $identity]] : [])];
    }

    public function test_webhooks_require_a_valid_signature_and_matching_body_hash(): void
    {
        $this->postJson('/api/webhooks/livekit', [])->assertUnauthorized();
        $meeting = Meeting::factory()->create();
        $this->deliver($this->event($meeting, 'room_started'), '{}')->assertUnauthorized();
        $this->assertDatabaseCount('livekit_webhook_events', 0);
        $this->assertSame('waiting', $meeting->fresh()->status);
    }

    public function test_verified_events_update_attendance_and_finish_meeting_idempotently(): void
    {
        $meeting = Meeting::factory()->create();
        $participant = MeetingParticipant::factory()->for($meeting)->create();
        $start = $this->event($meeting, 'room_started');
        $this->deliver($start)->assertNoContent();
        $this->deliver($start)->assertNoContent();
        $this->assertDatabaseCount('livekit_webhook_events', 1);
        $this->assertSame('active', $meeting->fresh()->status);
        $this->deliver($this->event($meeting, 'participant_joined', $participant->identity))->assertNoContent();
        $this->assertNotNull($participant->fresh()->joined_at);
        $this->deliver($this->event($meeting, 'participant_left', $participant->identity))->assertNoContent();
        $this->assertNotNull($participant->fresh()->left_at);
        $this->deliver($this->event($meeting, 'room_finished'))->assertNoContent();
        $this->assertSame('ended', $meeting->fresh()->status);
        $this->assertNotNull($meeting->fresh()->ended_at);
    }

    public function test_late_events_cannot_reopen_ended_meetings(): void
    {
        Queue::fake();
        $meeting = Meeting::factory()->create(['status' => 'ended', 'ended_at' => now()]);
        $this->deliver($this->event($meeting, 'room_started'))->assertNoContent();
        $this->assertSame('ended', $meeting->fresh()->status);
        Queue::assertPushed(DeleteLiveKitRoom::class);
    }

    public function test_reordered_leave_and_join_events_keep_both_timestamps(): void
    {
        $meeting = Meeting::factory()->create();
        $participant = MeetingParticipant::factory()->for($meeting)->create();
        $this->deliver($this->event($meeting, 'participant_left', $participant->identity))->assertNoContent();
        $event = $this->event($meeting, 'participant_joined', $participant->identity);
        $event['createdAt'] = time() - 5;
        $this->deliver($event)->assertNoContent();
        $this->assertTrue($participant->fresh()->joined_at->lessThan($participant->fresh()->left_at));
    }
}
