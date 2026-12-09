<?php

namespace Tests\Feature;

use App\Models\QuizMatch;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class QuizScoringTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_live_win_is_credited_once_and_uses_the_same_xp_as_the_profile_and_leaderboard(): void
    {
        $this->freezeTime();
        $host = User::factory()->create();
        $guest = User::factory()->create();
        $room = Room::create([
            'id' => Str::uuid()->toString(),
            'code' => 'XP1234',
            'host_id' => $host->id,
            'pack' => 'europe',
            'seconds' => 30,
            'phase' => 'playing',
            'position' => 0,
            'deadline' => now()->addSeconds(30),
            'players' => [$host->id => ['name' => 'Host', 'score' => 0], $guest->id => ['name' => 'Guest', 'score' => 0]],
            'questions' => [['prompt' => 'Question', 'options' => ['A', 'B'], 'answer' => 0, 'fact' => 'Fact']],
            'answers' => [],
        ]);
        $base = '/backend/api/rooms/'.$room->code;
        Sanctum::actingAs($host);
        $this->postJson($base.'/answer', ['position' => 0, 'choice' => 0])
            ->assertOk()->assertJsonPath('players.0.score', 0);
        $this->getJson('/backend/api/profile')->assertOk()->assertJsonPath('points', 0);

        Sanctum::actingAs($guest);
        $this->postJson($base.'/answer', ['position' => 0, 'choice' => 1])
            ->assertOk()->assertJsonPath('phase', 'review')->assertJsonPath('players.1.score', 1);
        $this->getJson('/backend/api/profile')->assertOk()->assertJsonPath('points', 1)
            ->assertJsonPath('streakProgress.todayXp', 1)->assertJsonPath('streakProgress.days.0.correct', 0);
        Sanctum::actingAs($host);
        $this->postJson($base.'/next', ['position' => 0])
            ->assertOk()->assertJsonPath('players.0.score', 8)->assertJsonPath('players.0.winBonus', 5);
        $this->postJson($base.'/next', ['position' => 0])->assertOk()->assertJsonPath('players.0.score', 8);
        $this->assertDatabaseCount('quiz_live_wins', 1);
        $this->getJson('/backend/api/profile')->assertOk()->assertJsonPath('points', 8)->assertJsonPath('streakProgress.todayXp', 8);
        $this->getJson('/backend/api/leaderboard')->assertOk()->assertJsonPath('0.score', 8);
    }

    public function test_legacy_scores_are_credited_at_two_xp_per_correct_answer(): void
    {
        $player = User::factory()->create();
        $match = QuizMatch::create([
            'id' => Str::uuid()->toString(),
            'user_id' => $player->id,
            'mode' => 'solo',
            'pack' => 'europe',
            'questions' => [],
            'answers' => [['combo' => 1], ['combo' => 2]],
            'points' => 1020,
            'correct' => 2,
            'question_count' => 10,
            'deadline' => now(),
            'finished_at' => now(),
        ]);
        Sanctum::actingAs($player);
        $this->getJson('/backend/api/profile')->assertOk()
            ->assertJsonPath('points', 4)->assertJsonPath('recentMatches.0.points', 4);
        $this->assertSame(1020, $match->refresh()->points);
    }

    public function test_wrong_solo_answers_earn_one_xp_and_timeouts_earn_none(): void
    {
        $this->freezeTime();
        $player = User::factory()->create();
        $question = ['id' => 'test', 'cat' => 'Test', 'prompt' => 'Question', 'options' => ['A', 'B'], 'answer' => 0, 'fact' => 'Fact'];
        $match = QuizMatch::create([
            'id' => Str::uuid()->toString(),
            'user_id' => $player->id,
            'mode' => 'solo',
            'pack' => 'europe',
            'questions' => [$question, $question],
            'answers' => [],
            'xp' => 0,
            'question_count' => 2,
            'deadline' => now()->addSeconds(30),
        ]);
        Sanctum::actingAs($player);
        $base = '/backend/api/matches/'.$match->id;
        $this->postJson($base.'/answer', ['position' => 0, 'choice' => 1])
            ->assertOk()->assertJsonPath('points', 1)->assertJsonPath('correct', 0);
        $this->postJson($base.'/answer', ['position' => 0, 'choice' => 1])->assertOk()->assertJsonPath('points', 1);
        $this->postJson($base.'/next', ['position' => 0])->assertOk()->assertJsonPath('position', 1);
        $this->travel(31)->seconds();
        $this->postJson($base.'/answer', ['position' => 1, 'choice' => 0])
            ->assertOk()->assertJsonPath('finished', true)->assertJsonPath('points', 1);
        $this->getJson('/backend/api/profile')->assertOk()
            ->assertJsonPath('points', 1)->assertJsonPath('streakProgress.todayXp', 1);
    }
}
