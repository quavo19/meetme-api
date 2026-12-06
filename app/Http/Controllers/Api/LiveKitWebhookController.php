<?php

namespace App\Http\Controllers\Api;

use Agence104\LiveKit\WebhookReceiver;
use App\Http\Controllers\Controller;
use App\Jobs\DeleteLiveKitRoom;
use App\Models\Meeting;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class LiveKitWebhookController extends Controller
{
    public function __invoke(Request $request): Response
    {
        abort_unless(config('services.livekit.key') && config('services.livekit.secret'), 503, 'LiveKit is not configured.');
        try {
            $event = (new WebhookReceiver(config('services.livekit.key'), config('services.livekit.secret')))
                ->receive($request->getContent(), $request->header('Authorization'));
        } catch (Throwable) {
            abort(401, 'Invalid LiveKit webhook signature or payload.');
        }
        abort_unless($event->getId() && $event->getCreatedAt(), 422, 'Webhook event id and timestamp are required.');
        DB::transaction(function () use ($event): void {
            $inserted = DB::table('livekit_webhook_events')->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'event_id' => $event->getId(),
                'event_type' => $event->getEvent(),
                'received_at' => now(),
            ]);
            if (! $inserted || ! $event->getRoom()) {
                return;
            }
            $meeting = Meeting::where('code', $event->getRoom()->getName())->lockForUpdate()->first();
            if (! $meeting) {
                return;
            }
            $sid = $event->getRoom()->getSid();
            if ($meeting->livekit_room_sid && $sid && $meeting->livekit_room_sid !== $sid) {
                if ($meeting->status === 'ended') {
                    DeleteLiveKitRoom::dispatch($meeting->code)->afterCommit();
                }

                return;
            }
            $time = CarbonImmutable::createFromTimestamp((int) $event->getCreatedAt());
            if ($meeting->status === 'ended') {
                if (in_array($event->getEvent(), ['room_started', 'participant_joined'], true)) {
                    DeleteLiveKitRoom::dispatch($meeting->code)->afterCommit();
                }

                return;
            }
            if ($sid && ! $meeting->livekit_room_sid) {
                $meeting->update(['livekit_room_sid' => $sid]);
            }
            switch ($event->getEvent()) {
                case 'room_started':
                    $meeting->update(['status' => 'active', 'started_at' => $meeting->started_at ?? $time]);
                    break;
                case 'participant_joined':
                case 'participant_left':
                    $identity = $event->getParticipant()?->getIdentity();
                    $participant = $identity ? $meeting->participants()->where('identity', $identity)->first() : null;
                    if (! $participant) {
                        break;
                    }
                    if ($event->getEvent() === 'participant_joined') {
                        $participant->update(['joined_at' => $participant->joined_at ?? $time]);
                        $meeting->update(['status' => 'active', 'started_at' => $meeting->started_at ?? $time]);
                    } else {
                        $participant->update(['left_at' => $participant->left_at ?? $time]);
                    }
                    break;
                case 'room_finished':
                    $meeting->update(['status' => 'ended', 'ended_at' => $time]);
                    $meeting->participants()->whereNotNull('joined_at')->whereNull('left_at')->update(['left_at' => $time]);
                    break;
            }
        });

        return response()->noContent();
    }
}
