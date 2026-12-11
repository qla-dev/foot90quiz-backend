<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequireQuizAdmin;
use App\Models\QuizMatch;
use App\Services\DailyQuizPlan;
use App\Services\QuizQuestionSelection;
use App\Services\StreakProgress;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DailyQuizPlanController extends Controller
{
    public function show(Request $request): View
    {
        $input = $request->validate(['day' => ['nullable', 'date_format:Y-m-d']]);
        $today = StreakProgress::day();
        $day = $input['day'] ?? $today->toDateString();
        $published = DB::table('daily_quiz_plans')->whereNotNull('questions')->where('day', '>=', $today->toDateString())
            ->pluck('day')->flip();
        $next = $today;
        while ($published->has($next->toDateString()) || ($next->eq($today) && QuizMatch::where('daily_date', $today->toDateString())->exists())) {
            $next = $next->addDay();
        }
        $plan = DB::table('daily_quiz_plans')->where('day', $day)->first();
        $round = $plan?->questions === null ? DailyQuizPlan::forDay($day) : DailyQuizPlan::questions($plan);
        $locked = $day < $today->toDateString() || $round !== null || QuizMatch::where('daily_date', $day)->exists();

        return view('quiz-admin', [
            'screen' => 'daily',
            'day' => $day,
            'nextOpenDay' => $next->toDateString(),
            'round' => $round,
            'levels' => DailyQuizPlan::LEVELS,
            'candidates' => $locked ? collect() : QuizQuestionSelection::pool('europe')->sortBy('prompt')
                ->groupBy(QuizQuestionSelection::difficulty(...)),
            'locked' => $locked,
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $today = StreakProgress::day()->toDateString();
        $input = $request->validate([
            'day' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$today],
            'questions' => ['required', 'array', 'list', 'size:10'],
            'questions.*' => ['required', 'string', 'max:80', 'distinct'],
        ]);
        DailyQuizPlan::publish($input['day'], $input['questions']);

        return redirect()->route(RequireQuizAdmin::routeName('daily'), ['day' => $input['day']])->with('saved', 'Daily Challenge published.');
    }
}
