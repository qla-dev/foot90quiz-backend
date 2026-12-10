<?php

namespace App\Services;

use App\Models\QuizMatch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DailyQuizPlan
{
    public const DEFAULT_ORDER = [1, 1, 2, 1, 2, 2, 3, 2, 3, 3];

    public static function forDay(string $day, Collection $pool): Collection
    {
        $plan = DB::table('daily_quiz_plans')->where('day', $day)->first();
        if ($plan?->questions !== null) {
            return collect(json_decode($plan->questions, true, flags: JSON_THROW_ON_ERROR));
        }

        return DB::transaction(function () use ($day, $pool) {
            $plan = self::lock($day);
            if ($plan->questions !== null) {
                return collect(json_decode($plan->questions, true, flags: JSON_THROW_ON_ERROR));
            }

            $existing = QuizMatch::where('daily_date', $day)->orderBy('created_at')->orderBy('id')->first(['questions']);
            $order = self::order($plan);
            $questions = $existing
                ? collect($existing->questions)
                : QuizQuestionSelection::ordered($pool->sortBy(fn (array $q) => hash('sha256', $day.':'.$q['id'])), $order);
            abort_if($questions->count() !== count($order), 503, 'There are too few questions in the Daily Challenge pack.');
            if ($existing) {
                $byId = $pool->keyBy('id');
                $questions = $questions->map(fn (array $question) => $question + [
                    'difficulty' => QuizQuestionSelection::difficulty($byId->get($question['id'], $question)),
                ]);
                $order = $questions->map(QuizQuestionSelection::difficulty(...))->all();
            }

            DB::table('daily_quiz_plans')->where('day', $day)->update([
                'difficulty_order' => json_encode($order, JSON_THROW_ON_ERROR),
                'questions' => json_encode($questions->all(), JSON_THROW_ON_ERROR),
            ]);

            return $questions;
        }, 3);
    }

    public static function schedule(string $day, array $order): void
    {
        DB::transaction(function () use ($day, $order) {
            $plan = self::lock($day);
            if ($plan->questions !== null || QuizMatch::where('daily_date', $day)->exists()) {
                throw ValidationException::withMessages(['day' => 'This Daily Challenge is already published. Choose another date.']);
            }

            $available = QuizQuestionSelection::pool('europe')->countBy(QuizQuestionSelection::difficulty(...));
            foreach (array_count_values($order) as $level => $count) {
                if ($count > $available->get($level, 0)) {
                    throw ValidationException::withMessages(['difficulty' => "The European pack has too few level {$level} questions for this order."]);
                }
            }

            DB::table('daily_quiz_plans')->where('day', $day)->update([
                'difficulty_order' => json_encode($order, JSON_THROW_ON_ERROR),
            ]);
        }, 3);
    }

    public static function order(?object $plan): array
    {
        return $plan?->difficulty_order === null
            ? self::DEFAULT_ORDER
            : json_decode($plan->difficulty_order, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function lock(string $day): object
    {
        DB::table('daily_quiz_plans')->insertOrIgnore(['day' => $day]);

        return DB::table('daily_quiz_plans')->where('day', $day)->lockForUpdate()->first();
    }
}
