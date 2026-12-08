<?php

namespace Tests\Feature;

use App\Services\StreakProgress;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class StreakProgressTest extends TestCase
{
    public function test_streak_requires_both_goals_and_includes_answers_across_modes(): void
    {
        config(['app.timezone' => 'UTC']);
        $today = CarbonImmutable::parse('2026-12-08', StreakProgress::TIMEZONE);
        $result = (new StreakProgress)->summarize($today, [
            $this->match('2026-12-05', '2026-12-05 21:00:00', 10),
            $this->match('2026-12-06', '2026-12-06 21:00:00', 7),
            $this->match(null, null, 2, '2026-12-06'),
            $this->match('2026-12-07', '2026-12-07 21:00:00', 5),
            $this->match(null, '2026-12-07 23:10:00', 12),
        ], [(object) ['day' => '2026-12-06', 'correct' => 1], (object) ['day' => '2026-12-07', 'correct' => 5]]);

        $this->assertSame(3, $result['current']);
        $this->assertSame(3, $result['best']);
        $this->assertSame([
            ['date' => '2026-12-05', 'correct' => 10, 'dailyCompleted' => true, 'completed' => true],
            ['date' => '2026-12-06', 'correct' => 10, 'dailyCompleted' => true, 'completed' => true],
            ['date' => '2026-12-07', 'correct' => 10, 'dailyCompleted' => true, 'completed' => true],
            ['date' => '2026-12-08', 'correct' => 12, 'dailyCompleted' => false, 'completed' => false],
        ], $result['days']);
    }

    public function test_a_missed_day_breaks_the_streak(): void
    {
        $today = CarbonImmutable::parse('2026-12-08', StreakProgress::TIMEZONE);
        $result = (new StreakProgress)->summarize($today, [
            $this->match('2026-12-06', '2026-12-06 12:00:00', 10),
            $this->match('2026-12-07', '2026-12-07 12:00:00', 9),
        ], []);

        $this->assertSame(0, $result['current']);
        $this->assertSame(1, $result['best']);
    }

    private function match(?string $daily, ?string $finished, int $correct, ?string $day = null): object
    {
        return (object) [
            'daily_date' => $daily,
            'finished_at' => $finished,
            'answers' => json_encode([
                ...array_fill(0, $correct, ['combo' => 1, 'day' => $day]),
                ['combo' => 0, 'day' => $day],
            ], JSON_THROW_ON_ERROR),
        ];
    }
}
