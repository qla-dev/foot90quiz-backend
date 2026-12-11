<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\StreakProgress;
use Carbon\CarbonImmutable;
use Database\Seeders\DailyQuizPlanSeeder;
use Database\Seeders\QuestionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OfflineQuizTest extends TestCase
{
    use RefreshDatabase;

    public function test_downloaded_daily_syncs_once_and_credits_only_personal_xp(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', StreakProgress::TIMEZONE));
        $this->seed(QuestionSeeder::class);
        $this->seed(DailyQuizPlanSeeder::class);
        Sanctum::actingAs(User::factory()->connected()->create());
        $catalog = $this->getJson('/backend/api/offline/catalog/europe')->assertOk()->json();
        $day = $catalog['from'];
        $daily = $catalog['daily'][$day];
        $questions = collect($daily['questions'])->keyBy('question.id');
        $answers = array_map(function (string $id) use ($questions) {
            $item = $questions[$id];

            return $item + ['choice' => $item['question']['answer'], 'remainingMs' => 20000];
        }, $daily['ids']);
        $answers[0]['choice'] = ($answers[0]['choice'] + 1) % 4;
        $answers[1]['remainingMs'] = 0;
        $payload = [
            'id' => Str::uuid()->toString(),
            'mode' => 'daily',
            'pack' => 'europe',
            'seconds' => 30,
            'from' => $day,
            'until' => $catalog['until'],
            'day' => $day,
            'dailySignature' => $daily['signature'],
            'answers' => $answers,
        ];

        $this->assertCount(3, $catalog['daily']);
        $this->assertCount(30, collect($catalog['daily'])->pluck('ids')->flatten()->unique());
        $snapshot = DB::table('daily_quiz_plans')->where('day', $day)->value('questions');
        $changed = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        $changed[0]['prompt'] = 'The round was replaced after this download.';
        DB::table('daily_quiz_plans')->where('day', $day)->update(['questions' => json_encode($changed, JSON_THROW_ON_ERROR)]);
        $this->postJson('/backend/api/offline/matches', $payload)->assertUnprocessable();
        DB::table('daily_quiz_plans')->where('day', $day)->update(['questions' => $snapshot]);

        $this->postJson('/backend/api/offline/matches', $payload)->assertOk()
            ->assertJsonPath('status', 'recorded')->assertJsonPath('points', 22);
        $this->postJson('/backend/api/offline/matches', $payload)->assertOk()
            ->assertJsonPath('status', 'alreadyRecorded')->assertJsonPath('points', 22);
        $this->postJson('/backend/api/offline/matches', array_replace($payload, ['id' => Str::uuid()->toString()]))
            ->assertOk()->assertJsonPath('status', 'alreadyRecorded');
        $this->getJson('/backend/api/profile')->assertOk()->assertJsonPath('points', 22)
            ->assertJsonPath('streakProgress.todayXp', 22)->assertJsonPath('streakProgress.days.0.dailyCompleted', true);
        $this->getJson('/backend/api/leaderboard')->assertOk()->assertExactJson([]);
        $this->assertDatabaseCount('quiz_matches', 1);
    }

    public function test_sync_rejects_tampered_questions_and_another_accounts_catalog(): void
    {
        $this->seed(QuestionSeeder::class);
        $player = User::factory()->connected()->create();
        Sanctum::actingAs($player);
        $catalog = $this->getJson('/backend/api/offline/catalog/europe')->assertOk()->json();
        $answers = collect($catalog['questions'])->reject(fn (array $entry) => ! empty($entry['question']['clues']))
            ->take(5)->values()->map(fn (array $entry) => $entry + [
                'choice' => null, 'remainingMs' => 0,
            ])->all();
        $payload = [
            'id' => Str::uuid()->toString(),
            'mode' => 'rush',
            'pack' => 'europe',
            'seconds' => 12,
            'from' => $catalog['from'],
            'until' => $catalog['until'],
            'day' => $catalog['from'],
            'answers' => $answers,
        ];
        $tampered = $payload;
        $tampered['answers'][0]['question']['answer'] = ($answers[0]['question']['answer'] + 1) % 4;
        $this->postJson('/backend/api/offline/matches', $tampered)->assertUnprocessable();
        Sanctum::actingAs(User::factory()->connected()->create());
        $this->postJson('/backend/api/offline/matches', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('quiz_matches', 0);
    }
}
