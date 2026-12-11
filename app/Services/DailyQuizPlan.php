<?php

namespace App\Services;

use App\Models\Question;
use App\Models\QuizMatch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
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

    public static function isOriginal(Collection $round): bool
    {
        return $round->isNotEmpty() && $round->every(fn (array $question) => str_starts_with($question['id'], 'daily-'));
    }

    public static function publish(string $day, array $authored, bool $replacePackRound = false): void
    {
        $input = Validator::make(['questions' => $authored], [
            'questions' => ['required', 'array', 'list', 'size:10'],
            'questions.*' => ['required', 'array:prompt,options,answer,fact'],
            'questions.*.prompt' => ['required', 'string', 'max:400'],
            'questions.*.options' => ['required', 'array', 'list', 'size:4'],
            'questions.*.options.*' => ['required', 'string', 'max:200'],
            'questions.*.answer' => ['required', 'integer', 'between:0,3'],
            'questions.*.fact' => ['required', 'string', 'max:600'],
        ])->validate();

        DB::transaction(function () use ($day, $input, $replacePackRound) {
            DB::table('daily_quiz_plans')->insertOrIgnore(['day' => $day]);
            $plan = DB::table('daily_quiz_plans')->where('day', $day)->lockForUpdate()->first();
            $canReplace = $replacePackRound && $day > StreakProgress::day()->toDateString()
                && $plan->questions !== null && ! self::isOriginal(self::questions($plan));
            if (($plan->questions !== null && ! $canReplace) || QuizMatch::where('daily_date', $day)->exists()) {
                throw ValidationException::withMessages(['day' => 'This Daily Challenge is already published. Choose another date.']);
            }

            $usedPrompts = Question::query()->get(['content'])->pluck('content.prompt')
                ->concat(DB::table('daily_quiz_plans')->whereNotNull('questions')->where('day', '!=', $day)
                    ->get(['questions'])->flatMap(fn (object $round) => self::questions($round)->pluck('prompt')))
                ->mapWithKeys(fn (string $prompt) => [Str::slug($prompt) => true])->all();
            $questions = [];
            foreach ($input['questions'] as $index => $question) {
                $prompt = Str::squish($question['prompt']);
                $promptKey = Str::slug($prompt);
                $options = array_map(Str::squish(...), $question['options']);
                if ($promptKey === '' || isset($usedPrompts[$promptKey])) {
                    throw ValidationException::withMessages(["questions.{$index}.prompt" => 'Write a new question for this date. This prompt is already in use or empty.']);
                }
                if (count(array_unique(array_map(Str::lower(...), $options))) !== 4) {
                    throw ValidationException::withMessages(["questions.{$index}.options" => 'Enter four different answer choices.']);
                }
                $usedPrompts[$promptKey] = true;
                $questions[] = [
                    'id' => 'daily-'.$day.'-'.($index + 1),
                    'prompt' => $prompt,
                    'cat' => 'Daily Challenge',
                    'options' => $options,
                    'answer' => (int) $question['answer'],
                    'fact' => Str::squish($question['fact']),
                    'difficulty' => self::LEVELS[$index],
                ];
            }

            DB::table('daily_quiz_plans')->where('day', $day)->update([
                'difficulty_order' => json_encode(self::LEVELS, JSON_THROW_ON_ERROR),
                'questions' => json_encode($questions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
        }, 3);
    }

    private static function previousRound(string $day): ?Collection
    {
        $match = QuizMatch::where('daily_date', $day)->orderBy('created_at')->orderBy('id')->first(['questions']);

        return $match ? collect($match->questions) : null;
    }
}
