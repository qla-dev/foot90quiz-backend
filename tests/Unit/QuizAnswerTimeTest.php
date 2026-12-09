<?php

namespace Tests\Unit;

use App\Models\QuizMatch;
use App\Services\QuizScoring;
use PHPUnit\Framework\TestCase;

class QuizAnswerTimeTest extends TestCase
{
    public function test_existing_matches_and_daily_keep_their_original_timers(): void
    {
        foreach (['solo' => 30, 'whoami' => 45, 'rush' => 12, 'daily' => 30] as $mode => $seconds) {
            $this->assertSame($seconds, (new QuizMatch(['mode' => $mode]))->answerTime());
        }

        $this->assertSame(30, (new QuizMatch(['mode' => 'daily', 'answer_seconds' => 60]))->answerTime());
    }

    public function test_scoring_rewards_speed_and_consecutive_correct_answers(): void
    {
        foreach (QuizMatch::ANSWER_TIMES as $seconds) {
            $this->assertSame(2, QuizScoring::correctAnswer($seconds * 500 - 1, $seconds, 1));
            $this->assertSame(3, QuizScoring::correctAnswer($seconds * 500, $seconds, 2));
            $this->assertSame(3, QuizScoring::correctAnswer($seconds * 500 - 1, $seconds, 3));
            $this->assertSame(4, QuizScoring::correctAnswer($seconds * 500, $seconds, 3));
        }
    }
}
