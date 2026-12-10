<?php

namespace Tests\Feature;

use App\Models\QuizMatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CountryLeaderboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_country_comes_from_the_request_ip(): void
    {
        config(['services.quiz_country_url' => 'https://country.example']);
        Http::preventStrayRequests();
        Http::fake(['https://country.example/8.8.8.8' => Http::response(['country' => 'BA'])]);

        $token = $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->withHeaders([
            'CF-IPCountry' => 'DE', 'X-Forwarded-For' => '1.1.1.1',
        ])->postJson('/api/guest', ['countryCode' => 'DE'])->assertCreated()->json('token');

        $this->assertSame('BA', User::sole()->country_code);
        $this->withToken($token)->getJson('/api/profile')->assertOk()->assertJsonPath('countryCode', 'BA');
        $this->postJson('/api/guest')->assertCreated();
        Http::assertSentCount(1);
    }

    public function test_country_ranks_only_players_in_the_signed_in_country(): void
    {
        $viewer = $this->playerWithScore('BA', 20);
        $localLeader = $this->playerWithScore('BA', 30);
        $worldLeader = $this->playerWithScore('DE', 40);

        $this->getJson('/api/leaderboard/country')->assertUnauthorized();
        Sanctum::actingAs($viewer);

        $this->getJson('/api/leaderboard')->assertOk()->assertJsonCount(3)
            ->assertJsonPath('0.id', $worldLeader->id)->assertJsonPath('2.id', $viewer->id);
        $this->getJson('/api/leaderboard/country?countryCode=DE')->assertOk()
            ->assertJsonPath('countryCode', 'BA')->assertJsonCount(2, 'leaders')
            ->assertJsonPath('leaders.0.id', $localLeader->id)->assertJsonPath('leaders.0.rank', 1)
            ->assertJsonPath('leaders.1.id', $viewer->id)->assertJsonPath('leaders.1.rank', 2);
    }

    public function test_existing_players_get_a_country_from_a_public_ip_and_local_sessions_have_a_fallback(): void
    {
        config(['services.quiz_country_url' => 'https://country.example']);
        Http::preventStrayRequests();
        Http::fake(['https://country.example/1.1.1.1' => Http::response(['country' => 'ES'])]);
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/leaderboard/country')->assertOk()->assertExactJson(['countryCode' => null, 'leaders' => []]);
        Http::assertNothingSent();
        $this->withServerVariables(['REMOTE_ADDR' => '1.1.1.1'])->getJson('/api/leaderboard/country')
            ->assertOk()->assertExactJson(['countryCode' => 'ES', 'leaders' => []]);
        $this->assertSame('ES', $user->refresh()->country_code);
        Http::assertSentCount(1);
    }

    private function playerWithScore(string $country, int $xp): User
    {
        $user = User::factory()->create(['country_code' => $country]);
        QuizMatch::create([
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'mode' => 'solo', 'pack' => 'europe',
            'questions' => [], 'answers' => [], 'xp' => $xp, 'question_count' => 10,
            'deadline' => now(), 'finished_at' => now(),
        ]);

        return $user;
    }
}
