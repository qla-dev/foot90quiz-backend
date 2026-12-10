<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\QuizMatch;
use App\Models\Room;
use App\Models\User;
use App\Services\DailyQuizPlan;
use App\Services\QuizQuestionSelection;
use App\Services\StreakProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class QuizDifficultyTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_seeded_questions_have_a_valid_difficulty(): void
    {
        $this->seed();
        $questions = Question::query()->get()->pluck('content')->keyBy('id');
        $this->assertCount(565, $questions);
        foreach ($questions as $question) {
            $this->assertContains($question['difficulty'], [1, 2, 3]);
            if (isset($question['catalogueId'])) {
                $this->assertSame($questions[$question['catalogueId']]['difficulty'], $question['difficulty']);
            }
        }
    }

    public function test_standard_rounds_apply_each_preset_and_host_choices_reach_party_and_live_rooms(): void
    {
        $this->seed();
        Sanctum::actingAs(User::factory()->create());
        foreach ([
            'beginner' => [16, 4, 0], 'amateur' => [12, 7, 1], 'semi-pro' => [7, 10, 3],
            'professional' => [3, 10, 7], 'world-class' => [0, 6, 14],
        ] as $preset => $expected) {
            $id = Str::uuid()->toString();
            $this->postJson('/api/matches', ['id' => $id, 'mode' => 'solo', 'pack' => 'europe', 'count' => 20, 'difficulty' => $preset])->assertOk();
            $round = collect(QuizMatch::findOrFail($id)->questions);
            $this->assertCount(20, $round->unique('id'));
            $this->assertSame($expected, $this->mix($round->all()));
        }

        $party = $this->postJson('/api/party/questions', ['pack' => 'europe', 'count' => 10, 'difficulty' => 'world-class'])->assertOk()->json();
        $this->assertSame([0, 3, 7], $this->mix($party));
        $id = Str::uuid()->toString();
        $this->postJson('/api/rooms', ['id' => $id, 'name' => 'Host', 'pack' => 'europe', 'seconds' => 30, 'difficulty' => 'beginner'])->assertOk();
        $this->assertSame([8, 2, 0], $this->mix(Room::findOrFail($id)->questions));
    }

    public function test_unavailable_levels_fill_from_the_nearest_unpicked_questions(): void
    {
        $pool = collect([
            ['id' => 'a', 'difficulty' => 1], ['id' => 'b', 'difficulty' => 2],
            ['id' => 'c', 'difficulty' => 2], ['id' => 'd', 'difficulty' => 2],
        ]);
        $round = QuizQuestionSelection::ordered($pool, [3, 2, 1, 3]);
        $this->assertSame(['c', 'b', 'a', 'd'], $round->pluck('id')->all());
    }

    public function test_manual_daily_order_is_shared_and_frozen_when_downloaded(): void
    {
        $this->seed();
        $this->artisan('quiz-admin:password')->expectsQuestion('Dashboard password', 'daily-test-password')->assertSuccessful();
        $this->post('/admin/login', ['username' => 'qla.dev', 'password' => 'daily-test-password'])->assertRedirect('/admin');
        $day = StreakProgress::day()->toDateString();
        $order = [3, 2, 1, 3, 2, 1, 2, 1, 2, 3];
        $this->get('/admin/daily?day='.$day)->assertOk()->assertSee('Difficulty order');
        $this->post('/admin/daily', ['day' => $day, 'difficulty' => $order])->assertRedirect('/admin/daily?day='.$day);

        Sanctum::actingAs(User::factory()->create());
        $catalog = $this->getJson('/api/offline/catalog/europe')->assertOk()->json();
        $ids = $catalog['daily'][$day]['ids'];
        $questions = collect($catalog['questions'])->keyBy('question.id');
        $this->assertSame($order, array_map(fn (string $id) => $questions[$id]['question']['difficulty'], $ids));
        $this->assertCount(10, array_unique($ids));
        $this->assertSame(DailyQuizPlan::DEFAULT_ORDER, array_map(fn (string $id) => $questions[$id]['question']['difficulty'],
            $catalog['daily'][StreakProgress::day()->addDay()->toDateString()]['ids']));

        $this->post('/admin/daily', ['day' => $day, 'difficulty' => DailyQuizPlan::DEFAULT_ORDER])->assertSessionHasErrors('day');
        $this->get('/admin/daily?day='.$day)->assertOk()->assertSee('This date is locked');

        $edited = Question::findOrFail($ids[0]);
        $edited->content = array_replace($edited->content, ['difficulty' => 1]);
        $edited->save();
        Sanctum::actingAs(User::factory()->create());
        $id = Str::uuid()->toString();
        $this->postJson('/api/matches', ['id' => $id, 'mode' => 'daily', 'pack' => 'europe', 'count' => 10, 'difficulty' => 'beginner'])
            ->assertOk()->assertJsonPath('question.id', $ids[0])->assertJsonPath('question.difficulty', 3);
        $this->assertSame($ids, collect(QuizMatch::findOrFail($id)->questions)->pluck('id')->all());
        $download = $this->getJson('/api/offline/catalog/europe')->assertOk()->json('daily.'.$day);
        $this->assertSame($ids, collect($download['questions'])->pluck('question.id')->all());
        $this->assertSame($order, collect($download['questions'])->pluck('question.difficulty')->all());
    }

    private function mix(array $round): array
    {
        $counts = array_count_values(array_column($round, 'difficulty'));

        return [$counts[1] ?? 0, $counts[2] ?? 0, $counts[3] ?? 0];
    }
}
