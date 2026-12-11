<?php

namespace App\Services;

use App\Models\QuizMatch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DailyQuizPlan
{
    public const CURATED_FROM = '2026-12-12';

    public const LEVELS = [1, 1, 2, 2, 3, 3, 3, 3, 3, 3];

    public static function forDay(string $day): ?Collection
    {
        $plan = DB::table('daily_quiz_plans')->where('day', $day)->first();
        if ($plan?->questions !== null) {
            return self::questions($plan);
        }

        return $day < self::CURATED_FROM ? self::previousRound($day) : null;
    }

    public static function questions(object $plan): Collection
    {
        return collect(json_decode($plan->questions, true, flags: JSON_THROW_ON_ERROR));
    }

    public static function publish(string $day, array $ids): void
    {
        DB::transaction(function () use ($day, $ids) {
            DB::table('daily_quiz_plans')->insertOrIgnore(['day' => $day]);
            $plan = DB::table('daily_quiz_plans')->where('day', $day)->lockForUpdate()->first();
            if ($plan->questions !== null || QuizMatch::where('daily_date', $day)->exists()) {
                throw ValidationException::withMessages(['day' => 'This Daily Challenge is already published. Choose another date.']);
            }

            $bank = QuizQuestionSelection::pool('europe')->keyBy('id');
            $questions = collect($ids)->map(fn (string $id) => $bank->get($id));
            if (count($ids) !== count(self::LEVELS) || count(array_unique($ids)) !== count($ids) || $questions->contains(null)) {
                throw ValidationException::withMessages(['questions' => 'Choose 10 different questions from the European question bank.']);
            }

            $levels = $questions->map(QuizQuestionSelection::difficulty(...))->all();
            $mix = $levels;
            sort($mix);
            if ($mix !== self::LEVELS) {
                throw ValidationException::withMessages(['questions' => 'Choose 2 easy, 2 medium and 6 hard questions.']);
            }

            DB::table('daily_quiz_plans')->where('day', $day)->update([
                'difficulty_order' => json_encode($levels, JSON_THROW_ON_ERROR),
                'questions' => json_encode($questions->values()->all(), JSON_THROW_ON_ERROR),
            ]);
        }, 3);
    }

    private static function previousRound(string $day): ?Collection
    {
        $match = QuizMatch::where('daily_date', $day)->orderBy('created_at')->orderBy('id')->first(['questions']);

        return $match ? collect($match->questions) : null;
    }
}
