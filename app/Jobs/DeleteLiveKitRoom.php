<?php

namespace App\Jobs;

use App\Services\LiveKitService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DeleteLiveKitRoom implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public string $room) {}

    public function backoff(): array
    {
        return [5, 15, 60, 120];
    }

    public function handle(LiveKitService $livekit): void
    {
        $livekit->deleteRoom($this->room);
    }
}
