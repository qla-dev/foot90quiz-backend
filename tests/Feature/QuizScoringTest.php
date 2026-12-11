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

    public function test_profile_uses_finished_matches_for_achievements_and_returns_the_latest_ten_results(): void
    {
        $player = User::factory()->connected()->create();
        $base = [
            'user_id' => $player->id, 'mode' => 'solo', 'pack' => 'europe',
            'questions' => [['cat' => 'Player knowledge', 'answer' => 0]],
            'answers' => [['choice' => 0]], 'correct' => 1, 'question_count' => 10, 'deadline' => now(),
        ];
        $matches = [];
        for ($index = 0; $index < 11; $index++) {
            $matches[] = QuizMatch::create($base + [
                'id' => Str::uuid()->toString(), 'finished_at' => now()->subDays(11 - $index),
            ]);
        }
        $rush = QuizMatch::create(array_replace($base, [
            'id' => Str::uuid()->toString(), 'mode' => 'rush', 'pack' => 'world',
            'correct' => 5, 'question_count' => 5, 'finished_at' => now(),
        ]));
        QuizMatch::create(array_replace($base, [
            'id' => Str::uuid()->toString(), 'pack' => 'world', 'correct' => 9,
        ]));

        Sanctum::actingAs($player);

        $this->getJson('/api/profile')->assertOk()->assertJsonCount(10, 'recentMatches')
            ->assertJsonPath('recentMatches.0.id', $rush->id)
            ->assertJsonPath('recentMatches.9.id', $matches[2]->id)
            ->assertJsonPath('achievementProgress', [
                'correct' => 16, 'worldCorrect' => 5, 'bestRush' => 5, 'playerKnowledgeCorrect' => 5,
            ]);
    }

    public function test_a_live_win_is_credited_once_and_uses_the_same_xp_as_the_profile_and_leaderboard(): void
    {
        $this->freezeTime();
        $host = User::factory()->connected()->create();
        $guest = User::factory()->connected()->create();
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
            ->assertOk()->assertJsonPath('phase', 'review')
            ->assertJsonPath('players.0.score', 2)->assertJsonPath('players.1.score', 0);
        $this->getJson('/backend/api/profile')->assertOk()->assertJsonPath('points', 0)
            ->assertJsonPath('streakProgress.todayXp', 0)->assertJsonPath('streakProgress.days.0.correct', 0);
        Sanctum::actingAs($host);
        $this->postJson($base.'/next', ['position' => 0])
            ->assertOk()->assertJsonPath('players.0.score', 7)->assertJsonPath('players.0.winBonus', 5);
        $this->postJson($base.'/next', ['position' => 0])->assertOk()->assertJsonPath('players.0.score', 7);
        $this->assertDatabaseCount('quiz_live_wins', 1);
        $this->getJson('/backend/api/profile')->assertOk()->assertJsonPath('points', 7)->assertJsonPath('streakProgress.todayXp', 7);
        $this->getJson('/backend/api/leaderboard')->assertOk()->assertJsonPath('0.score', 7);
    }

    public function test_legacy_scores_are_credited_at_two_xp_per_correct_answer(): void
    {
        $player = User::factory()->connected()->create();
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

    public function test_solo_only_credits_xp_for_correct_answers_with_bonuses(): void
    {
        $this->freezeTime();
        $player = User::factory()->connected()->create();
        $question = ['id' => 'test', 'cat' => 'Test', 'prompt' => 'Question', 'options' => ['A', 'B'], 'answer' => 0, 'fact' => 'Fact'];
        $match = QuizMatch::create([
            'id' => Str::uuid()->toString(),
            'user_id' => $player->id,
            'mode' => 'solo',
            'pack' => 'europe',
            'questions' => array_fill(0, 5, $question),
            'answers' => [],
            'xp' => 0,
            'question_count' => 5,
            'deadline' => now()->addSeconds(30),
        ]);
        Sanctum::actingAs($player);
        $base = '/backend/api/matches/'.$match->id;
        $this->postJson($base.'/answer', ['position' => 0, 'choice' => 1])
            ->assertOk()->assertJsonPath('points', 0)->assertJsonPath('correct', 0);
        $this->postJson($base.'/answer', ['position' => 0, 'choice' => 1])->assertOk()->assertJsonPath('points', 0);
        $this->postJson($base.'/next', ['position' => 0])->assertOk()->assertJsonPath('position', 1);
        $this->travel(31)->seconds();
        $this->postJson($base.'/answer', ['position' => 1, 'choice' => 0])
            ->assertOk()->assertJsonPath('points', 0);
        foreach ([2 => 2, 3 => 4, 4 => 7] as $position => $points) {
            $this->postJson($base.'/next', ['position' => $position - 1])->assertOk()->assertJsonPath('position', $position);
            $this->postJson($base.'/answer', ['position' => $position, 'choice' => 0])
                ->assertOk()->assertJsonPath('points', $points)->assertJsonPath('finished', $position === 4);
        }
        $this->getJson('/backend/api/profile')->assertOk()
            ->assertJsonPath('points', 7)->assertJsonPath('streakProgress.todayXp', 7);
    }
}
