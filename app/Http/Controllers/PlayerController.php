<?php

namespace App\Http\Controllers;

use App\Models\QuizMatch;
use App\Models\User;
use App\Services\StreakProgress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PlayerController extends Controller
{
    public function guest(): JsonResponse
    {
        $token = DB::transaction(function () {
            $user = User::create([
                'name' => 'Player',
                'email' => Str::uuid().'@guest.invalid',
                'password' => Str::random(48),
            ]);

            return $user->createToken('quiz guest')->plainTextToken;
        });

        return response()->json(['token' => $token], 201);
    }

    public function show(Request $request): array
    {
        $user = $request->user();
        $completed = QuizMatch::where('user_id', $user->id)->whereNotNull('finished_at');
        $stats = (clone $completed)->selectRaw(
            'COUNT(*) AS played, SUM(correct) AS correct, SUM(question_count) AS total, MAX(CASE WHEN question_count = 10 THEN correct ELSE 0 END) AS best, SUM(points) AS points'
        )->first();
        $today = QuizController::today();
        $activity = [];
        for ($day = $today->subDays(6); $day <= $today; $day = $day->addDay()) {
            $activity[$day->toDateString()] = 0;
        }
        foreach ((clone $completed)->where('finished_at', '>=', $today->subDays(6)->utc())
            ->get(['finished_at', 'points']) as $match) {
            $date = $match->finished_at->setTimezone('Europe/Sarajevo')->toDateString();
            if (array_key_exists($date, $activity)) {
                $activity[$date] += $match->points;
            }
        }
        $recentMatches = (clone $completed)->latest('finished_at')->orderByDesc('id')->limit(4)
            ->get(['id', 'mode', 'correct', 'question_count', 'points', 'finished_at'])
            ->map(fn (QuizMatch $match) => [
                'id' => $match->id,
                'mode' => $match->mode,
                'correct' => $match->correct,
                'count' => $match->question_count,
                'points' => $match->points,
                'finishedAt' => $match->finished_at->toISOString(),
            ])->all();
        $streak = app(StreakProgress::class)->forPlayer($user->id);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'worldTokens' => $user->world_tokens,
            'played' => (int) $stats->played,
            'accuracy' => $stats->total ? (int) round($stats->correct * 100 / $stats->total) : null,
            'best' => (int) $stats->best,
            'points' => (int) $stats->points,
            'streak' => $streak['current'],
            'streakProgress' => $streak,
            'activity' => collect($activity)->map(fn (int $points, string $date) => [
                'date' => $date, 'points' => $points,
            ])->values()->all(),
            'recentMatches' => $recentMatches,
            'signInMethods' => Schema::hasTable('quiz_social_identities')
                ? DB::table('quiz_social_identities')->where('user_id', $user->id)->orderBy('provider')->pluck('provider')->all()
                : [],
        ];
    }

    public function update(Request $request): array
    {
        $request->user()->update($request->validate(['name' => ['required', 'string', 'max:18']]));

        return $this->show($request);
    }

    public function leaderboard(): array
    {
        return QuizMatch::query()
            ->join('users', 'users.id', '=', 'quiz_matches.user_id')
            ->whereNotNull('finished_at')
            ->groupBy('users.id', 'users.name')
            ->selectRaw('users.id, users.name, SUM(quiz_matches.points) AS score')
            ->orderByDesc('score')
            ->orderBy('users.id')
            ->limit(50)
            ->get()
            ->map(fn ($row, $index) => [
                'id' => $row->id,
                'rank' => $index + 1,
                'name' => $row->name,
                'score' => (int) $row->score,
            ])->all();
    }
}
