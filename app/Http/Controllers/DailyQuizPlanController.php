<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequireQuizAdmin;
use App\Models\QuizMatch;
use App\Services\DailyQuizCover;
use App\Services\DailyQuizPlan;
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
        $playedDays = QuizMatch::query()->whereNotNull('daily_date')->select('daily_date as day')->distinct()->toBase();
        $published = DB::table('daily_quiz_plans')->whereNotNull('questions')->select('day')
            ->union($playedDays)->pluck('day')->flip();
        $next = $today;
        while ($published->has($next->toDateString())) {
            $next = $next->addDay();
        }
        $plan = DB::table('daily_quiz_plans')->where('day', $day)->first();
        $round = $plan?->questions === null ? DailyQuizPlan::forDay($day) : DailyQuizPlan::questions($plan);
        $locked = $day < $today->toDateString() || $published->has($day);

        return view('quiz-admin', [
            'screen' => 'daily',
            'day' => $day,
            'today' => $today->toDateString(),
            'publishedDays' => $published->keys()->all(),
            'nextOpenDay' => $next->toDateString(),
            'round' => $round,
            'cover' => DailyQuizCover::url($plan?->cover_path),
            'levels' => DailyQuizPlan::LEVELS,
            'locked' => $locked,
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $today = StreakProgress::day()->toDateString();
        $input = $request->validate([
            'day' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$today],
            'questions' => ['required', 'array', 'list', 'size:10'],
        ]);
        DailyQuizPlan::publish($input['day'], $input['questions']);

        return redirect()->route(RequireQuizAdmin::routeName('daily'), ['day' => $input['day']])->with('saved', 'Daily Challenge published.');
    }
}
