<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequireQuizAdmin;
use App\Models\QuizMatch;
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
        $published = DB::table('daily_quiz_plans')->whereNotNull('questions')->where('day', '>=', $today->toDateString())
            ->pluck('day')->flip();
        $next = $today;
        while ($published->has($next->toDateString()) || ($next->eq($today) && QuizMatch::where('daily_date', $today->toDateString())->exists())) {
            $next = $next->addDay();
        }
        $plan = DB::table('daily_quiz_plans')->where('day', $day)->first();

        return view('quiz-admin', [
            'screen' => 'daily',
            'day' => $day,
            'nextOpenDay' => $next->toDateString(),
            'order' => DailyQuizPlan::order($plan),
            'locked' => $day < $today->toDateString() || $plan?->questions !== null || QuizMatch::where('daily_date', $day)->exists(),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $today = StreakProgress::day()->toDateString();
        $input = $request->validate([
            'day' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$today],
            'difficulty' => ['required', 'array', 'list', 'size:10'],
            'difficulty.*' => ['required', 'integer', 'between:1,3'],
        ]);
        DailyQuizPlan::schedule($input['day'], array_map('intval', $input['difficulty']));

        return redirect()->route(RequireQuizAdmin::routeName('daily'), ['day' => $input['day']])->with('saved', 'Daily Challenge order saved.');
    }
}
