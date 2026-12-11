<?php

namespace App\Http\Controllers;

use App\Models\Question;
use App\Models\QuizMatch;
use App\Models\User;
use App\Services\DailyQuizCover;
use App\Services\DailyQuizPlan;
use App\Services\Foot90Pro;
use App\Services\QuizScoring;
use App\Services\StreakProgress;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OfflineQuizController extends Controller
{
    public function catalog(Request $request, string $pack, Foot90Pro $pro): array
    {
        abort_unless(in_array($pack, Question::PACKS, true), 404);
        $owner = $request->user()->id;
        $pro->authorizePack($request->user(), $pack);
        $today = StreakProgress::day();
        $from = $today->toDateString();
        $validUntil = $today->addDays(30)->toDateString();
        $questions = Question::where('pack', $pack)->orderBy('id')->get()->pluck('content');
        $signQuestion = fn (array $question) => [
            'question' => $question,
            'signature' => $this->sign(['question', $owner, $pack, $from, $validUntil, $question]),
        ];
        $daily = [];
        if ($pack === 'europe') {
            $byId = $questions->keyBy('id');
            $plans = DB::table('daily_quiz_plans')->whereNotNull('questions')
                ->where('day', '>=', $from)->where('day', '<', $validUntil)->orderBy('day')->get();
            foreach ($plans as $plan) {
                $date = $plan->day;
                $round = DailyQuizPlan::questions($plan);
                $ids = $round->pluck('id')->all();
                $daily[$date] = [
                    'ids' => $ids,
                    'signature' => $this->sign(['daily', $owner, $date, $ids]),
                    'cover' => DailyQuizCover::url($plan->cover_path),
                ];
                if ($round->contains(fn (array $question) => $byId->get($question['id']) !== $question)) {
                    $daily[$date]['questions'] = $round->map($signQuestion)->all();
                }
            }
        }

        return [
            'owner' => $owner,
            'linked' => true,
            'pack' => $pack,
            'from' => $from,
            'until' => $validUntil,
            'daily' => (object) $daily,
            'dailyCurated' => true,
            'questions' => $questions->map($signQuestion)->all(),
        ];
    }

    public function sync(Request $request): array
    {
        $input = $request->validate([
            'id' => ['required', 'uuid'],
            'mode' => ['required', Rule::in(['solo', 'daily', 'rush', 'whoami'])],
            'pack' => ['required', Rule::in(Question::PACKS)],
            'seconds' => ['required', 'integer', Rule::in(QuizMatch::ANSWER_TIMES)],
            'from' => ['required', 'date_format:Y-m-d'],
            'until' => ['required', 'date_format:Y-m-d'],
            'day' => ['required', 'date_format:Y-m-d'],
            'dailySignature' => ['required_if:mode,daily', 'nullable', 'string', 'size:64'],
            'answers' => ['required', 'array', 'min:5', 'max:20'],
            'answers.*.question' => ['required', 'array'],
            'answers.*.signature' => ['required', 'string', 'size:64'],
            'answers.*.choice' => ['present', 'nullable', 'integer', 'between:0,3'],
            'answers.*.remainingMs' => ['required', 'integer', 'min:0', 'max:60000'],
        ]);
        $owner = $request->user()->id;
        $mode = $input['mode'];
        $pack = $input['pack'];
        $today = StreakProgress::day()->toDateString();
        $day = $input['day'];
        abort_unless($input['from'] <= $day && $day <= $today && $day < $input['until'], 422, 'The match is outside the catalog dates.');
        $count = count($input['answers']);
        abort_unless(match ($mode) {
            'solo' => in_array($count, [10, 15, 20], true),
            'rush' => $pack === 'europe' && $count === 5,
            'daily' => $pack === 'europe' && $count === 10 && (int) $input['seconds'] === QuizMatch::seconds('daily'),
            'whoami' => $pack === 'europe' && $count === 10,
        }, 422, 'Invalid offline match format.');

        return DB::transaction(function () use ($input, $owner, $mode, $pack, $day, $count) {
            User::lockForUpdate()->findOrFail($owner);
            $existing = QuizMatch::where('user_id', $owner)->find($input['id']);
            if ($existing) {
                return ['status' => 'alreadyRecorded', 'points' => $existing->earnedXp()];
            }
            if ($mode === 'daily' && QuizMatch::where('user_id', $owner)->where('daily_date', $day)->exists()) {
                return ['status' => 'alreadyRecorded'];
            }

            $questions = $answers = [];
            $combo = $correct = $total = 0;
            $seconds = (int) $input['seconds'];
            foreach ($input['answers'] as $entry) {
                $question = $entry['question'];
                abort_unless(hash_equals($this->sign(['question', $owner, $pack, $input['from'], $input['until'], $question]),
                    $entry['signature']), 422, 'The question is not part of this download.');
                abort_unless(! empty($question['clues']) === ($mode === 'whoami'), 422, 'Invalid question for this mode.');
                abort_if(isset($questions[$question['id']]), 422, 'A question can only be answered once per match.');
                $questions[$question['id']] = $question;
                $remaining = min($seconds * 1000, (int) $entry['remainingMs']);
                $choice = $remaining > 0 && $entry['choice'] !== null ? (int) $entry['choice'] : null;
                $right = $choice === $question['answer'];
                $combo = $right ? $combo + 1 : 0;
                $earned = $right ? QuizScoring::correctAnswer($remaining, $seconds, $combo) : 0;
                $total += $earned;
                $correct += (int) $right;
                $answers[] = ['choice' => $choice, 'combo' => $combo, 'xp' => $earned, 'day' => $day];
            }
            if ($mode === 'daily') {
                abort_unless(hash_equals($this->sign(['daily', $owner, $day, array_keys($questions)]),
                    $input['dailySignature']), 422, 'The daily questions do not match the catalog.');
                if ($day >= DailyQuizPlan::CURATED_FROM) {
                    $round = DailyQuizPlan::forDay($day);
                    abort_unless($round?->all() === array_values($questions), 422, 'This Daily Challenge has changed. Refresh your offline download.');
                }
            }

            $finished = CarbonImmutable::parse($day, StreakProgress::TIMEZONE)->endOfDay()->min(now())->utc();
            QuizMatch::create([
                'id' => $input['id'],
                'user_id' => $owner,
                'mode' => $mode,
                'pack' => $pack,
                'offline' => true,
                'daily_date' => $mode === 'daily' ? $day : null,
                'questions' => array_values($questions),
                'answers' => $answers,
                'position' => $count - 1,
                'question_count' => $count,
                'answer_seconds' => $seconds,
                'xp' => $total,
                'correct' => $correct,
                'deadline' => $finished,
                'finished_at' => $finished,
            ]);

            return ['status' => 'recorded', 'points' => $total];
        }, 3);
    }

    private function sign(array $data): string
    {
        return hash_hmac('sha256', json_encode($data, JSON_THROW_ON_ERROR), config('app.key'));
    }
}
