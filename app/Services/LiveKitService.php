<?php

namespace App\Services;

use Agence104\LiveKit\AccessToken;
use Agence104\LiveKit\AccessTokenOptions;
use Agence104\LiveKit\RoomServiceClient;
use Agence104\LiveKit\VideoGrant;
use Livekit\TwirpError;

class LiveKitService
{
    public function generateToken(
        string $room,
        string $identity,
        string $name
    ): string {
        $options = (new AccessTokenOptions)
            ->setIdentity($identity)
            ->setName($name)
            ->setTtl(600);

        $grant = (new VideoGrant)
            ->setRoomJoin()
            ->setRoomName($room)
            ->setCanPublish()
            ->setCanSubscribe()
            ->setCanPublishData();

        return (new AccessToken(
            config('services.livekit.key'),
            config('services.livekit.secret')
        ))
            ->init($options)
            ->setGrant($grant)
            ->toJwt();
    }

    public function ensureConfigured(): void
    {
        $url = config('services.livekit.url');
        abort_unless(is_string($url) && preg_match('~^wss?://[^/\\s]+~', $url)
            && config('services.livekit.key') && config('services.livekit.secret'),
            503, 'LiveKit is not configured on the API server.');
    }

    public function deleteRoom(string $room): void
    {
        $this->ensureConfigured();
        $url = preg_replace(['~^wss:~', '~^ws:~'], ['https:', 'http:'], config('services.livekit.url'));
        $client = new RoomServiceClient($url, config('services.livekit.key'), config('services.livekit.secret'));
        try {
            $client->deleteRoom($room);
        } catch (TwirpError $exception) {
            if ($exception->getErrorCode() !== 'not_found') {
                throw $exception;
            }
        }
    }
}
