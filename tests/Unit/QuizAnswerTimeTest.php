<?php

namespace Tests\Unit;

use App\Models\QuizMatch;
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

    public function test_custom_timers_change_the_deadline_without_increasing_the_speed_bonus_ceiling(): void
    {
        foreach (['solo' => 30, 'whoami' => 45, 'rush' => 12] as $mode => $default) {
            $match = new QuizMatch(['mode' => $mode, 'answer_seconds' => 60]);

            $this->assertSame(60, $match->answerTime());
            $this->assertSame($default * 12, $match->speedBonus(60000));
            $this->assertSame((int) ceil($default / 2) * 12, $match->speedBonus(30000));
        }
    }
}
