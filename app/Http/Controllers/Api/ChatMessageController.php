<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\MeetingParticipant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ChatMessageController extends Controller
{
    private function participant(Request $request, Meeting $meeting): MeetingParticipant
    {
        $token = $request->header('X-Participant-Token', '');
        abort_unless(is_string($token) && strlen($token) === 64, 403, 'Join this meeting before using chat.');
        $participant = $meeting->participants()->where('access_token_hash', hash('sha256', $token))
            ->where('access_token_expires_at', '>', now())->first();
        abort_unless($participant, 403, 'Your meeting chat access has expired. Join again.');

        return $participant;
    }

    private function messageData(ChatMessage $message): array
    {
        return [
            'id' => $message->id,
            'participant_id' => $message->participant_id,
            'name' => $message->participant->display_name,
            'body' => $message->body,
            'created_at' => $message->created_at,
        ];
    }

    public function index(Request $request, Meeting $meeting): JsonResponse
    {
        $user = $request->user('sanctum');
        $hasHistoryAccess = $user && ($meeting->host_id === $user->id || $meeting->participants()->where('user_id', $user->id)->exists());
        if (! $hasHistoryAccess) {
            $this->participant($request, $meeting);
        }
        $messages = $meeting->messages()->with('participant')->orderByDesc('created_at')->orderByDesc('id')->cursorPaginate(100);
        $messages->through(fn (ChatMessage $message) => $this->messageData($message));

        return response()->json($messages)->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, Meeting $meeting): JsonResponse
    {
        $participant = $this->participant($request, $meeting);
        $data = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
            'client_id' => ['required', 'uuid'],
        ]);
        $message = DB::transaction(function () use ($meeting, $participant, $data): ChatMessage {
            $locked = Meeting::whereKey($meeting->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->status === 'ended', 410, 'This meeting has ended.');
            abort_if($participant->fresh()->left_at !== null, 403, 'Join the meeting again before sending messages.');

            return $locked->messages()->firstOrCreate(
                ['participant_id' => $participant->id, 'client_id' => $data['client_id']],
                ['body' => $data['body']],
            );
        });

        return response()->json(['message' => $this->messageData($message)], $message->wasRecentlyCreated ? 201 : 200)
            ->header('Cache-Control', 'no-store');
    }
}
