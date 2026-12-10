<?php

namespace Tests\Feature;

use App\Models\QuizMatch;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeleteProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_authenticated_profile_can_be_deleted_and_its_data_is_removed(): void
    {
        $player = User::factory()->create();
        $other = User::factory()->create();
        $token = $player->createToken('device')->plainTextToken;
        $secondToken = $player->createToken('other device');
        $hostedRoom = $this->room($player, [$player->id => ['name' => 'Player', 'score' => 0]]);
        $otherPlayers = [$other->id => ['name' => 'Host', 'score' => 0]];
        $joinedRoom = $this->room($other, $otherPlayers + [$player->id => ['name' => 'Player', 'score' => 1]]);
        $joinedRoom->update(['answers' => [$other->id => 1, $player->id => 0]]);
        $match = QuizMatch::create([
            'id' => (string) Str::uuid(), 'user_id' => $player->id, 'mode' => 'solo',
            'pack' => 'europe', 'questions' => [], 'answers' => [], 'question_count' => 5, 'deadline' => now(),
        ]);
        DB::table('quiz_social_identities')->insert([
            'user_id' => $player->id, 'provider' => 'google', 'subject_hash' => str_repeat('a', 64),
        ]);

        $this->deleteJson('/api/profile', ['profileId' => $player->id])->assertUnauthorized();
        $this->withToken($token)->deleteJson('/api/profile', ['profileId' => $other->id])->assertConflict();
        $this->assertModelExists($player);
        $this->assertModelExists($other);

        $this->deleteJson('/api/profile', ['profileId' => $player->id])->assertOk()->assertJsonPath('deleted', true);

        $this->assertModelMissing($player);
        $this->assertModelExists($other);
        $this->assertModelMissing($match);
        $this->assertModelMissing($hostedRoom);
        $this->assertSame($otherPlayers, $joinedRoom->refresh()->players);
        $this->assertSame([$other->id => 1], $joinedRoom->answers);
        $this->assertDatabaseMissing('quiz_social_identities', ['user_id' => $player->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $player->id]);
        $this->app['auth']->forgetGuards();
        $this->withToken($secondToken->plainTextToken)->getJson('/api/profile')->assertUnauthorized();
    }

    private function room(User $host, array $players): Room
    {
        return Room::create([
            'id' => (string) Str::uuid(), 'code' => Str::upper(Str::random(6)), 'host_id' => $host->id,
            'pack' => 'europe', 'seconds' => 30, 'phase' => 'lobby',
            'players' => $players, 'questions' => [], 'answers' => [],
        ]);
    }
}
