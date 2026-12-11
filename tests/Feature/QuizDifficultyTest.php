<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\QuizMatch;
use App\Models\Room;
use App\Models\User;
use App\Services\DailyQuizPlan;
use App\Services\QuizQuestionSelection;
use App\Services\StreakProgress;
use Carbon\CarbonImmutable;
use Database\Seeders\DailyQuizPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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
        Sanctum::actingAs(User::factory()->connected()->create());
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

    public function test_published_daily_questions_are_shared_and_frozen_online_and_offline(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', StreakProgress::TIMEZONE));
        $this->seed();
        $this->artisan('quiz-admin:password')->expectsQuestion('Dashboard password', 'daily-test-password')->assertSuccessful();
        $this->post('/admin/login', ['username' => 'qla.dev', 'password' => 'daily-test-password'])->assertRedirect('/admin');
        $day = StreakProgress::day()->toDateString();
        $questions = DailyQuizPlanSeeder::rounds()[$day];
        $ids = array_map(fn (int $slot) => 'daily-'.$day.'-'.$slot, range(1, 10));
        $this->get('/admin/daily?day='.$day)->assertOk()->assertSee('Write 10 original questions');
        $invalid = $questions;
        $invalid[9]['prompt'] = Question::findOrFail('p08')->content['prompt'];
        $this->post('/admin/daily', ['day' => $day, 'questions' => $invalid])->assertSessionHasErrors('questions.9.prompt');

        Sanctum::actingAs(User::factory()->connected()->create());
        $this->getJson('/api/offline/catalog/europe')->assertOk()->assertJsonPath('daily', []);
        $this->postJson('/api/matches', ['id' => Str::uuid()->toString(), 'mode' => 'daily', 'pack' => 'europe', 'count' => 10])
            ->assertConflict();
        $this->post('/admin/daily', ['day' => $day, 'questions' => $questions])->assertRedirect('/admin/daily?day='.$day);

        $catalog = $this->getJson('/api/offline/catalog/europe')->assertOk()->json();
        $this->assertSame([$day], array_keys($catalog['daily']));
        $this->assertSame($ids, $catalog['daily'][$day]['ids']);
        $this->assertEmpty(collect($catalog['questions'])->pluck('question.id')->intersect($ids));
        $this->assertSame(DailyQuizPlan::LEVELS, collect($catalog['daily'][$day]['questions'])->pluck('question.difficulty')->all());

        $this->post('/admin/daily', ['day' => $day, 'questions' => $questions])->assertSessionHasErrors('day');
        $this->get('/admin/daily?day='.$day)->assertOk()->assertSee('Published questions');

        Sanctum::actingAs(User::factory()->connected()->create());
        $id = Str::uuid()->toString();
        $this->postJson('/api/matches', ['id' => $id, 'mode' => 'daily', 'pack' => 'europe', 'count' => 10, 'difficulty' => 'beginner'])
            ->assertOk()->assertJsonPath('question.id', $ids[0])->assertJsonPath('question.difficulty', 1)
            ->assertJsonPath('question.prompt', $questions[0]['prompt'])
            ->assertJsonPath('dailyDate', $day);
        $this->assertSame($ids, collect(QuizMatch::findOrFail($id)->questions)->pluck('id')->all());
        $download = $this->getJson('/api/offline/catalog/europe')->assertOk()->json('daily.'.$day);
        $this->assertSame($ids, collect($download['questions'])->pluck('question.id')->all());
        $this->assertSame(DailyQuizPlan::LEVELS, collect($download['questions'])->pluck('question.difficulty')->all());
    }

    public function test_daily_cover_can_be_uploaded_before_publication_and_replaced_afterward(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', StreakProgress::TIMEZONE));
        $this->seed();
        Storage::fake('local');
        $day = '2026-12-12';
        $this->post('/admin/daily/cover', ['day' => $day])->assertRedirect('/admin/login');
        $this->artisan('quiz-admin:password')->expectsQuestion('Dashboard password', 'daily-test-password')->assertSuccessful();
        $this->post('/admin/login', ['username' => 'qla.dev', 'password' => 'daily-test-password'])->assertRedirect('/admin');
        $this->get('/admin/daily?day='.$day)->assertOk()->assertSee('Upload cover')->assertSee('Default cover');
        $this->get('/admin/daily/default-image?day='.$day)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->post('/admin/daily/cover', ['day' => $day, 'cover' => UploadedFile::fake()->create('notes.pdf')])
            ->assertSessionHasErrors('cover');

        $firstUrl = $this->post('/admin/daily/cover', [
            'day' => $day,
            'cover' => UploadedFile::fake()->image('first.png', 320, 180),
        ], ['Accept' => 'application/json'])->assertOk()->json('cover');
        $this->assertNull(DailyQuizPlan::forDay($day));
        $this->get($firstUrl)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->seed(DailyQuizPlanSeeder::class);
        $round = DailyQuizPlan::forDay($day)->all();
        $this->get('/admin/daily?day='.$day)->assertOk()->assertSee('Replace cover')->assertSee('Published questions')
            ->assertSee('flatpickr.min.js')->assertSee('New Daily Challenge')->assertDontSee('Next open date')
            ->assertViewHas('nextOpenDay', '2026-12-15')
            ->assertViewHas('publishedDays', fn (array $days) => collect($days)->sort()->values()->all() === ['2026-12-12', '2026-12-13', '2026-12-14']);

        $secondUrl = $this->post('/admin/daily/cover', [
            'day' => $day,
            'cover' => UploadedFile::fake()->image('replacement.jpg', 480, 270),
        ], ['Accept' => 'application/json'])->assertOk()->json('cover');
        $this->assertNotSame($firstUrl, $secondUrl);
        $this->assertSame($round, DailyQuizPlan::forDay($day)->all());
        $this->get($firstUrl)->assertOk();
        $this->getJson('/backend/api/daily/cover')->assertExactJson(['day' => $day, 'cover' => $secondUrl]);

        Sanctum::actingAs(User::factory()->connected()->create());
        $this->getJson('/api/offline/catalog/europe')->assertOk()->assertJsonPath('daily.'.$day.'.cover', $secondUrl);
        $matchId = Str::uuid()->toString();
        $this->postJson('/api/matches', [
            'id' => $matchId, 'mode' => 'daily', 'pack' => 'europe', 'count' => 10,
        ])->assertOk()->assertJsonPath('dailyCover', $secondUrl)->assertJsonPath('question.id', $round[0]['id']);

        $historicalMatch = QuizMatch::findOrFail($matchId)->replicate();
        $historicalMatch->id = Str::uuid()->toString();
        $historicalMatch->daily_date = '2026-12-10';
        $historicalMatch->save();
        $this->get('/admin/daily?day=2026-12-10')->assertOk()->assertSee('Published questions')
            ->assertViewHas('publishedDays', fn (array $days) => in_array($historicalMatch->daily_date, $days, true));
    }

    private function mix(array $round): array
    {
        $counts = array_count_values(array_column($round, 'difficulty'));

        return [$counts[1] ?? 0, $counts[2] ?? 0, $counts[3] ?? 0];
    }
}
