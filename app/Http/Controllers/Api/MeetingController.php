<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\DeleteLiveKitRoom;
use App\Models\Meeting;
use App\Services\LiveKitService;
use App\Services\MeetingCodeGenerator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class MeetingController extends Controller
{
    public function store(Request $request, MeetingCodeGenerator $codes): JsonResponse
    {
        $data = $request->validate(['title' => ['nullable', 'string', 'max:100']]);
        for ($attempt = 0; $attempt < 10; $attempt++) {
            try {
                $meeting = DB::transaction(fn () => Meeting::create([
                    'host_id' => $request->user()->id,
                    'code' => $codes->generate(),
                    'title' => $data['title'] ?? null,
                ]));

                return response()->json(['meeting' => $meeting], 201);
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === 9) {
                    throw $exception;
                }
            }
        }
        abort(503, 'Could not allocate a meeting code.');
    }

    public function show(Meeting $meeting): JsonResponse
    {
        return response()->json(['meeting' => $meeting, 'joinable' => $meeting->status !== 'ended']);
    }

    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        return response()->json(Meeting::query()
            ->where(fn ($query) => $query->where('host_id', $userId)
                ->orWhereHas('participants', fn ($participants) => $participants->where('user_id', $userId)))
            ->withCount('participants')->latest()->paginate(20));
    }

    public function join(Request $request, Meeting $meeting, LiveKitService $livekit): JsonResponse
    {
        $user = $request->user('sanctum');
        abort_if($request->bearerToken() && ! $user, 401);
        $data = $request->validate(['name' => [$user ? 'sometimes' : 'required', 'string', 'max:80']]);
        $livekit->ensureConfigured();
        $secret = bin2hex(random_bytes(32));
        $result = DB::transaction(function () use ($meeting, $user, $data, $secret, $livekit): array {
            $locked = Meeting::whereKey($meeting->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->status === 'ended', 410, 'This meeting has ended.');
            $participant = $locked->participants()->create([
                'user_id' => $user?->id,
                'identity' => (string) Str::uuid(),
                'display_name' => $data['name'] ?? $user->name,
                'access_token_hash' => hash('sha256', $secret),
                'access_token_expires_at' => now()->addDay(),
            ]);

            return [
                'token' => $livekit->generateToken($locked->code, $participant->identity, $participant->display_name),
                'url' => config('services.livekit.url'),
                'room' => $locked->code,
                'title' => $locked->title ?? 'Meetme meeting',
                'meeting' => $locked,
                'participant' => $participant,
                'participant_token' => $secret,
                'is_host' => $locked->isHostedBy($user),
            ];
        });

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    public function end(Request $request, Meeting $meeting, LiveKitService $livekit): JsonResponse
    {
        abort_unless($meeting->isHostedBy($request->user()), 403, 'Only the meeting creator can end this meeting.');
        DB::transaction(function () use ($meeting): void {
            $locked = Meeting::whereKey($meeting->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'ended') {
                $locked->update(['status' => 'ended', 'ended_at' => now()]);
                $locked->participants()->whereNotNull('joined_at')->whereNull('left_at')->update(['left_at' => now()]);
            }
        });
        try {
            $livekit->deleteRoom($meeting->code);
        } catch (Throwable $exception) {
            report($exception);
            DeleteLiveKitRoom::dispatch($meeting->code);

            return response()->json(['meeting' => $meeting->fresh(), 'message' => 'Meeting ended. LiveKit room cleanup is queued.'], 202);
        }

        return response()->json(['meeting' => $meeting->fresh()]);
    }
}
