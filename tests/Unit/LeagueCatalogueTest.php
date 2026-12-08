<?php

namespace Tests\Unit;

use App\Models\Question;
use PHPUnit\Framework\TestCase;

class LeagueCatalogueTest extends TestCase
{
    public function test_each_competition_supports_a_twenty_question_match(): void
    {
        $directory = dirname(__DIR__, 2).'/database/seeders';
        $base = json_decode(file_get_contents($directory.'/questions.json'), true, flags: JSON_THROW_ON_ERROR);
        $league = json_decode(file_get_contents($directory.'/league-questions.json'), true, flags: JSON_THROW_ON_ERROR);
        $slugs = array_diff(Question::PACKS, ['europe', 'world']);
        $counts = array_fill_keys($slugs, 0);
        $seen = array_fill_keys(array_column($base, 'id'), true);
        $prompts = [];

        foreach ($league as $question) {
            $this->assertArrayHasKey($question['pack'], $counts);
            $this->assertArrayNotHasKey($question['id'], $seen);
            $this->assertLessThanOrEqual(32, strlen($question['id']));
            $this->assertEmpty($question['clues'] ?? []);
            $this->assertNotEmpty($question['prompt']);
            $this->assertNotEmpty($question['fact']);
            $this->assertCount(4, array_unique($question['options']));
            $this->assertArrayHasKey($question['answer'], $question['options']);

            $key = $question['pack'].':'.$question['prompt'];
            $this->assertArrayNotHasKey($key, $prompts);
            $prompts[$key] = true;
            $seen[$question['id']] = true;
            $counts[$question['pack']]++;
        }

        foreach ($counts as $pack => $count) {
            $this->assertGreaterThanOrEqual(20, $count, $pack);
        }
    }
}
