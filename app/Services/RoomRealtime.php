<?php

namespace App\Services;

use App\Models\Room;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Log;
use Throwable;

class RoomRealtime
{
    public const EVENT = 'room.updated';

    public static function forRoom(Room $room): ?array
    {
        $settings = config('broadcasting.connections.pusher');
        if (config('broadcasting.default') !== 'pusher' || empty($settings['key']) ||
            empty($settings['secret']) || empty($settings['app_id']) || empty($settings['options']['cluster'])) {
            return null;
        }

        return [
            'key' => $settings['key'],
            'cluster' => $settings['options']['cluster'],
            'channel' => 'private-foot90-room.'.$room->id,
        ];
    }

    public function publish(Room $room): void
    {
        $realtime = self::forRoom($room);
        if ($realtime === null) {
            return;
        }

        try {
            Broadcast::connection('pusher')->getPusher()->trigger($realtime['channel'], self::EVENT, []);
        } catch (Throwable $error) {
            // Polling keeps the room playable if the provider is down.
            Log::warning('Foot90 room broadcast failed.', ['room' => $room->id, 'exception_type' => $error::class]);
        }
    }
}
