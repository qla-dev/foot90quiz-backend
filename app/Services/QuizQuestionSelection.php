<?php

namespace App\Services;

use App\Models\Question;
use Illuminate\Support\Collection;

class QuizQuestionSelection
{
    public const DEFAULT_PRESET = 'semi-pro';

    public const PRESETS = [
        'beginner' => [1 => 80, 2 => 20, 3 => 0],
        'amateur' => [1 => 60, 2 => 35, 3 => 5],
        'semi-pro' => [1 => 35, 2 => 50, 3 => 15],
        'professional' => [1 => 15, 2 => 50, 3 => 35],
        'world-class' => [1 => 0, 2 => 30, 3 => 70],
    ];

    public static function pool(string $pack, bool $clues = false): Collection
    {
        return Question::where('pack', $pack)->where('has_clues', $clues)->get(['id', 'content'])->pluck('content');
    }

    public static function round(Collection $pool, int $count, string $preset): Collection
    {
        $slots = [];
        $remainders = [];
        foreach (self::PRESETS[$preset] as $level => $percent) {
            $weighted = $count * $percent;
            array_push($slots, ...array_fill(0, intdiv($weighted, 100), $level));
            $remainders[$level] = $weighted % 100;
        }
        arsort($remainders);
        array_push($slots, ...array_slice(array_keys($remainders), 0, $count - count($slots)));

        return self::ordered($pool->shuffle(), $slots)->shuffle();
    }

    public static function ordered(Collection $pool, array $slots): Collection
    {
        $levels = [1, 2, 3];
        $buckets = $pool->unique('id')->groupBy(fn (array $question) => self::difficulty($question));
        $questions = [];
        $missing = [];
        foreach ($slots as $index => $level) {
            $question = $buckets->get($level)?->shift();
            if ($question !== null) {
                $questions[$index] = $question;
            } else {
                $missing[$index] = $level;
            }
        }
        foreach ($missing as $index => $level) {
            $alternatives = $levels;
            usort($alternatives, fn (int $a, int $b) => abs($level - $a) <=> abs($level - $b) ?: $a <=> $b);
            foreach ($alternatives as $alternative) {
                $question = $buckets->get($alternative)?->shift();
                if ($question !== null) {
                    $questions[$index] = $question;
                    break;
                }
            }
        }
        ksort($questions);

        return collect(array_values($questions));
    }

    public static function difficulty(array $question): int
    {
        return match ($question['difficulty'] ?? null) {
            1, 3 => $question['difficulty'],
            default => 2,
        };
    }
}
