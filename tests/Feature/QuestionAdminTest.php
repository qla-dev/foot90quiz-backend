<?php

namespace Tests\Feature;

use App\Models\Question;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class QuestionAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_browse_seeded_packs_and_filter_questions(): void
    {
        $this->seed();
        $this->artisan('quiz-admin:password')->expectsQuestion('Dashboard password', 'test-dashboard-password')->assertSuccessful();

        $this->get('/admin')->assertRedirect('/admin/login');
        $this->from('/admin/login')->post('/admin/login', [
            'username' => 'qla.dev', 'password' => 'wrong',
        ])->assertSessionHasErrors('username');
        $this->post('/admin/login', ['username' => 'qla.dev', 'password' => 'test-dashboard-password'])
            ->assertRedirect('/admin');
        $this->get('/admin')->assertOk()->assertSee('565 questions across 8 packs')
            ->assertSee('Premier League')->assertSee('UEFA Champions League');
        $this->get('/admin?pack=premier&q=Blackburn+Rovers')->assertOk()
            ->assertSee('Which club won the Premier League in 1994–95?')->assertDontSee('Cristiano Ronaldo');
        $this->get('/admin?pack=europe&kind=clues')->assertOk()->assertSee('Who am I?');
        $this->post('/admin/logout')->assertRedirect('/admin/login');
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/backend/admin')->assertRedirect('/backend/admin/login');
        $this->get('/backend/admin/login')->assertOk()->assertSee('http://localhost/backend/admin/login');
    }

    public function test_admin_changes_are_saved_in_the_catalog_used_by_the_web_game(): void
    {
        $this->artisan('quiz-admin:password')->expectsQuestion('Dashboard password', 'test-dashboard-password')->assertSuccessful();
        $this->post('/admin/login', ['username' => 'qla.dev', 'password' => 'test-dashboard-password']);

        $input = [
            'pack' => 'europe', 'difficulty' => 3, 'cat' => 'Club history', 'prompt' => 'A test question?',
            'options' => ['One', 'Two', 'Three', 'Four'], 'answer' => 1, 'fact' => 'The answer is two.',
        ];
        $this->get('/admin/questions/new')->assertOk()->assertSee('Add question');
        $this->post('/admin/questions', $input)->assertRedirect('/admin?pack=europe');
        $question = Question::sole();
        $this->get("/admin/questions/{$question->id}/edit")->assertOk()->assertSee('A test question?');
        $this->getJson('/api/questions')->assertOk()->assertJsonPath('questions.0.answer', 1)
            ->assertJsonPath('questions.0.difficulty', 3);

        $input['answer'] = 2;
        $input['difficulty'] = 1;
        $input['clues'] = "First clue\nSecond clue\nThird clue\nFourth clue";
        $this->put("/admin/questions/{$question->id}", $input)->assertRedirect('/admin?pack=europe');
        $this->assertTrue($question->refresh()->has_clues);
        $this->getJson('/api/questions')->assertOk()->assertJsonPath('questions.0.answer', 2)
            ->assertJsonPath('questions.0.difficulty', 1)
            ->assertJsonPath('questions.0.clues.3', 'Fourth clue');
    }

    public function test_password_is_hashed_and_changing_it_revokes_the_current_dashboard_session(): void
    {
        $this->artisan('quiz-admin:password')->expectsQuestion('Dashboard password', 'test-dashboard-password')->assertSuccessful();
        $hash = DB::table('quiz_admins')->where('username', 'qla.dev')->value('password');
        $this->assertNotSame('test-dashboard-password', $hash);
        $this->assertTrue(Hash::check('test-dashboard-password', $hash));
        $oldHash = Hash::make('test-dashboard-password', ['rounds' => 5]);
        DB::table('quiz_admins')->where('username', 'qla.dev')->update(['password' => $oldHash]);
        $this->post('/admin/login', ['username' => 'qla.dev', 'password' => 'test-dashboard-password'])->assertRedirect('/admin');
        $this->assertNotSame($oldHash, DB::table('quiz_admins')->where('username', 'qla.dev')->value('password'));
        Auth::forgetGuards();
        $this->get('/admin')->assertOk();

        $this->artisan('quiz-admin:password')->expectsQuestion('Dashboard password', 'test-rotated-password')->assertSuccessful();
        Auth::forgetGuards();
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->post('/admin/login', ['username' => 'qla.dev', 'password' => 'test-dashboard-password'])->assertSessionHasErrors('username');
        $this->post('/admin/login', ['username' => 'qla.dev', 'password' => 'test-rotated-password'])->assertRedirect('/admin');
        $this->assertDatabaseCount('quiz_admins', 1);
        $this->get('/admin')->assertOk();
    }

    public function test_web_catalog_returns_the_existing_europe_and_world_questions_once(): void
    {
        $this->seed();

        $questions = collect($this->getJson('/api/questions')->assertOk()
            ->assertJsonCount(420, 'questions')->json('questions'));
        $this->assertSame(420, $questions->pluck('id')->unique()->count());
        $this->assertSame(['europe' => 275, 'world' => 145], $questions->countBy('pack')->sortKeys()->all());
        foreach ($questions as $question) {
            $this->assertNotEmpty($question['cat']);
            $this->assertNotEmpty($question['prompt']);
            $this->assertNotEmpty($question['fact']);
            $this->assertCount(4, $question['options']);
            $this->assertArrayHasKey($question['answer'], $question['options']);
        }
    }
}
