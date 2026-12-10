<?php

namespace App\Http\Controllers;

use App\Models\QuizMatch;
use App\Models\Room;
use App\Models\User;
use App\Services\PlayerCountry;
use App\Services\QuizScoring;
use App\Services\RoomRealtime;
use App\Services\StreakProgress;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PlayerController extends Controller
{
    public function guest(Request $request, PlayerCountry $countries): JsonResponse
    {
        $country = $countries->resolve($request);
        $token = DB::transaction(function () use ($country) {
            $user = new User([
                'name' => 'Player',
                'email' => Str::uuid().'@guest.invalid',
                'password' => Str::random(48),
            ]);
            $user->country_code = $country;
            $user->save();

            return $user->createToken('quiz guest')->plainTextToken;
        });

        return response()->json(['token' => $token], 201);
    }

    public function show(Request $request, PlayerCountry $countries): array
    {
        $user = $request->user();
        $completed = QuizMatch::where('user_id', $user->id)->whereNotNull('finished_at');
        $stats = (clone $completed)->selectRaw(
            "COUNT(*) AS played, SUM(correct) AS correct, SUM(question_count) AS total,
             MAX(CASE WHEN question_count = 10 THEN correct ELSE 0 END) AS best,
             SUM(CASE WHEN pack = 'world' THEN correct ELSE 0 END) AS world_correct,
             MAX(CASE WHEN mode = 'rush' AND question_count = 5 THEN correct ELSE 0 END) AS best_rush"
        )->first();
        $streak = app(StreakProgress::class)->forPlayer($user->id);
        $points = (int) (QuizScoring::totals($user->id)->first()?->score ?? 0);
        $today = QuizController::today();
        $activity = [];
        for ($day = $today->subDays(6); $day <= $today; $day = $day->addDay()) {
            $date = $day->toDateString();
            $activity[] = ['date' => $date, 'points' => $streak['xpByDay'][$date] ?? 0];
        }
        unset($streak['xpByDay']);
        $recentMatches = (clone $completed)->latest('finished_at')->orderByDesc('id')->limit(10)
            ->get(['id', 'mode', 'correct', 'question_count', 'xp', 'finished_at'])
            ->map(fn (QuizMatch $match) => [
                'id' => $match->id,
                'mode' => $match->mode,
                'correct' => $match->correct,
                'count' => $match->question_count,
                'points' => $match->earnedXp(),
                'finishedAt' => $match->finished_at->toISOString(),
            ])->all();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'countryCode' => $countries->forPlayer($request),
            'worldTokens' => $user->world_tokens,
            'played' => (int) $stats->played,
            'accuracy' => $stats->total ? (int) round($stats->correct * 100 / $stats->total) : null,
            'best' => (int) $stats->best,
            'points' => $points,
            'streak' => $streak['current'],
            'streakProgress' => $streak,
            'activity' => $activity,
            'recentMatches' => $recentMatches,
            'achievementProgress' => [
                'correct' => (int) $stats->correct,
                'worldCorrect' => (int) $stats->world_correct,
                'bestRush' => (int) $stats->best_rush,
                'playerKnowledgeCorrect' => $this->playerKnowledgeProgress($completed),
            ],
            'signInMethods' => Schema::hasTable('quiz_social_identities')
                ? DB::table('quiz_social_identities')->where('user_id', $user->id)->orderBy('provider')->pluck('provider')->all()
                : [],
        ];
    }

    private function playerKnowledgeProgress(Builder $completed): int
    {
        $correct = 0;
        $matches = (clone $completed)->where('correct', '>', 0)->select(['id', 'questions', 'answers'])->lazyById(100);
        foreach ($matches as $match) {
            $answers = $match->answers ?? [];
            foreach ($match->questions ?? [] as $index => $question) {
                if (($question['cat'] ?? null) === 'Player knowledge'
                    && isset($question['answer'], $answers[$index]['choice'])
                    && $answers[$index]['choice'] === $question['answer']
                    && ++$correct === 5) {
                    return $correct;
                }
            }
        }

        return $correct;
    }

    public function update(Request $request, PlayerCountry $countries): array
    {
        $request->user()->update($request->validate(['name' => ['required', 'string', 'max:18']]));

        return $this->show($request, $countries);
    }

    public function destroy(Request $request, RoomRealtime $realtime, StreakProgress $streak): JsonResponse
    {
        $id = $request->user()->id;
        $input = $request->validate(['profileId' => ['required', 'integer']]);
        abort_unless((int) $input['profileId'] === $id, 409, 'The active profile has changed.');

        DB::transaction(function () use ($id, $realtime, $streak) {
            $user = User::query()->lockForUpdate()->findOrFail($id);
            $rooms = Room::query()->where(function (Builder $query) use ($id) {
                $query->where('host_id', $id)
                    ->orWhereJsonContainsKey("players->$id")
                    ->orWhereJsonContainsKey("answers->$id");
            })->lockForUpdate()->lazyById(100);
            foreach ($rooms as $room) {
                if ($room->host_id !== $id) {
                    $before = $room->phaseNow();
                    $players = $room->players;
                    $answers = $room->answers;
                    unset($players[$id], $answers[$id]);
                    $room->update(['players' => $players, 'answers' => $answers]);
                    if ($before === 'playing' && $room->phaseNow() === 'review') {
                        $streak->revealLiveAnswers($room->id, $room->position);
                    }
                }
                DB::afterCommit(fn () => $realtime->publish($room));
            }
            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $id)->delete();
            $user->delete();
        }, 3);

        return response()->json(['deleted' => true]);
    }

    public function leaderboard(): array
    {
        return $this->rankings();
    }

    public function countryLeaderboard(Request $request, PlayerCountry $countries): JsonResponse
    {
        $country = $countries->forPlayer($request);

        return response()->json(['countryCode' => $country, 'leaders' => $country ? $this->rankings($country) : []])
            ->header('Cache-Control', 'private, no-store');
    }

    private function rankings(?string $country = null): array
    {
        return DB::query()->fromSub(QuizScoring::totals(), 'totals')
            ->join('users', 'users.id', '=', 'totals.user_id')
            ->select('users.id', 'users.name', 'totals.score')
            ->where('totals.score', '>', 0)
            ->when($country, fn ($query) => $query->where('users.country_code', $country))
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
