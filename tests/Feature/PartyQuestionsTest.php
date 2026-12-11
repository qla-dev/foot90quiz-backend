<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\QuestionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PartyQuestionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_party_can_prepare_a_full_round_without_recording_a_ranked_match(): void
    {
        $this->seed(QuestionSeeder::class);
        $player = User::factory()->connected()->create();

        $this->withToken($player->createToken('guest')->plainTextToken)
            ->postJson('/backend/api/party/questions', ['pack' => 'europe', 'count' => 18])
            ->assertOk()
            ->assertJsonCount(18)
            ->assertJsonStructure(['*' => ['id', 'prompt', 'options', 'correctIndex', 'fact']]);
        $this->assertDatabaseCount('quiz_matches', 0);
    }

    public function test_party_questions_preserve_pack_access_rules(): void
    {
        config(['services.revenuecat.secret_key' => null, 'services.revenuecat.public_key' => null]);

        $this->withToken(User::factory()->connected()->create()->createToken('guest')->plainTextToken)
            ->postJson('/backend/api/party/questions', ['pack' => 'world', 'count' => 10])
            ->assertForbidden();
    }
}
