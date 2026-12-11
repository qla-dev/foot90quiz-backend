<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class StreakProgress
{
    public const TIMEZONE = 'Europe/Sarajevo';

    public const TARGET = 10;

    public static function day(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay();
    }

    public function forPlayer(int $userId): array
    {
        $matches = DB::table('quiz_matches')->where('user_id', $userId)
            ->where(function ($query) {
                $query->where('correct', '>', 0)
                    ->orWhere('xp', '>', 0)
                    ->orWhere(fn ($daily) => $daily->whereNotNull('daily_date')->whereNotNull('finished_at'));
            })
            ->cursor(['answers', 'daily_date', 'finished_at']);
        $liveDays = DB::table('quiz_live_answers')->where('user_id', $userId)
            ->where('visible_after', '<=', now())
            ->selectRaw('day, SUM(CASE WHEN is_correct THEN 1 ELSE 0 END) AS correct, SUM(xp) AS xp')
            ->groupBy('day')->cursor();
        $today = self::day();
        $result = $this->summarize($today, $matches, $liveDays);
        $wins = DB::table('quiz_live_wins')->where('user_id', $userId)->where('day', '<=', $today->toDateString())
            ->selectRaw('day, SUM(xp) AS xp')->groupBy('day')->pluck('xp', 'day');
        foreach ($wins as $day => $xp) {
            $result['xpByDay'][$day] = ($result['xpByDay'][$day] ?? 0) + (int) $xp;
        }
        $result['todayXp'] = $result['xpByDay'][$result['today']] ?? 0;

        return $result;
    }

    public function recordLiveAnswer(string $roomId, int $position, int $userId, CarbonImmutable $deadline, int $xp, bool $correct): void
    {
        DB::table('quiz_live_answers')->insertOrIgnore([
            'room_id' => $roomId,
            'position' => $position,
            'user_id' => $userId,
            'day' => self::day()->toDateString(),
            'visible_after' => $deadline,
            'xp' => $xp,
            'is_correct' => $correct,
        ]);
    }

    public function revealLiveAnswers(string $roomId, int $position): void
    {
        DB::table('quiz_live_answers')->where('room_id', $roomId)->where('position', $position)
            ->where('visible_after', '>', now())->update(['visible_after' => now()]);
    }

    public function summarize(CarbonImmutable $today, iterable $matches, iterable $liveDays): array
    {
        $todayKey = $today->toDateString();
        $xpByDay = [];
        $days = [];
        foreach ($liveDays as $live) {
            if ($live->day <= $todayKey) {
                $days[$live->day] = ['correct' => (int) $live->correct, 'dailyCompleted' => false];
                $xpByDay[$live->day] = (int) ($live->xp ?? $live->correct * QuizScoring::LEGACY_CORRECT);
            }
        }
        foreach ($matches as $match) {
            $finishedDay = $match->finished_at
                ? CarbonImmutable::parse($match->finished_at, config('app.timezone'))->setTimezone(self::TIMEZONE)->toDateString()
                : null;
            if ($finishedDay && $match->daily_date === $finishedDay && $finishedDay <= $todayKey) {
                $days[$match->daily_date] ??= ['correct' => 0, 'dailyCompleted' => false];
                $days[$match->daily_date]['dailyCompleted'] = true;
            }

            foreach (json_decode($match->answers, true, flags: JSON_THROW_ON_ERROR) as $answer) {
                $correct = ($answer['combo'] ?? 0) > 0;
                $xp = $answer['xp'] ?? ($correct ? QuizScoring::LEGACY_CORRECT : 0);
                if ($xp === 0) {
                    continue;
                }
                // Older answers carry no date. Only completed matches have a known fallback date.
                $date = $answer['day'] ?? $finishedDay;
                if (! $date || $date > $todayKey) {
                    continue;
                }
                $days[$date] ??= ['correct' => 0, 'dailyCompleted' => false];
                $days[$date]['correct'] += (int) $correct;
                $xpByDay[$date] = ($xpByDay[$date] ?? 0) + $xp;
            }
        }

        ksort($days);
        $completed = [];
        $best = $run = 0;
        $previous = null;
        foreach ($days as $date => &$day) {
            $day['completed'] = $day['dailyCompleted'] && $day['correct'] >= self::TARGET;
            if ($day['completed']) {
                $completed[$date] = true;
                $dayBefore = CarbonImmutable::parse($date, self::TIMEZONE)->subDay()->toDateString();
                $run = $dayBefore === $previous ? $run + 1 : 1;
                $best = max($best, $run);
                $previous = $date;
            }
        }
        unset($day);

        $streak = 0;
        for ($day = isset($completed[$todayKey]) ? $today : $today->subDay(); isset($completed[$day->toDateString()]); $day = $day->subDay()) {
            $streak++;
        }

        return [
            'today' => $todayKey,
            'xpByDay' => $xpByDay,
            'target' => self::TARGET,
            'current' => $streak,
            'best' => $best,
            'days' => collect($days)->map(fn (array $day, string $date) => ['date' => $date, ...$day])->values()->all(),
        ];
    }
}
