<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RoomRealtimeTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_a_room_member_can_authorize_the_exact_private_channel(): void
    {
        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'test-key',
            'broadcasting.connections.pusher.secret' => 'test-secret',
            'broadcasting.connections.pusher.app_id' => '123',
            'broadcasting.connections.pusher.options.cluster' => 'us2',
        ]);
        $host = User::factory()->connected()->create();
        $room = Room::create([
            'id' => Str::uuid()->toString(),
            'code' => 'ABC123',
            'host_id' => $host->id,
            'pack' => 'europe',
            'seconds' => 15,
            'phase' => 'lobby',
            'position' => 0,
            'players' => [$host->id => ['name' => 'Host', 'score' => 0]],
            'questions' => [],
            'answers' => [],
        ]);
        $channel = 'private-foot90-room.'.$room->id;
        $payload = ['socket_id' => '123.456', 'channel_name' => $channel];
        $base = '/backend/api/rooms/'.$room->code;

        $this->withToken(User::factory()->connected()->create()->createToken('guest')->plainTextToken)
            ->postJson($base.'/realtime/auth', $payload)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withToken($host->createToken('guest')->plainTextToken)
            ->postJson($base.'/realtime/auth', [...$payload, 'channel_name' => 'private-other-room'])->assertForbidden();
        $this->getJson($base)->assertOk()->assertJsonPath('realtime.channel', $channel)
            ->assertJsonMissingPath('realtime.secret');
        $this->postJson($base.'/realtime/auth', $payload)->assertOk()->assertJsonPath(
            'auth', 'test-key:'.hash_hmac('sha256', '123.456:'.$channel, 'test-secret'),
        );
    }
}
