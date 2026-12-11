<?php

namespace App\Http\Controllers;

use App\Models\Question;
use App\Models\QuizMatch;
use App\Models\User;
use App\Services\DailyQuizPlan;
use App\Services\Foot90Pro;
use App\Services\QuizQuestionSelection;
use App\Services\QuizScoring;
use App\Services\StreakProgress;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class QuizController extends Controller
{
    public static function today(): CarbonImmutable
    {
        return StreakProgress::day();
    }

    public function partyQuestions(Request $request, Foot90Pro $pro): array
    {
        $input = $request->validate([
            'pack' => ['required', Rule::in(Question::PACKS)],
            'count' => ['required', 'integer', 'between:6,20'],
            'difficulty' => ['sometimes', 'required', Rule::in(array_keys(QuizQuestionSelection::PRESETS))],
        ]);
        $pro->authorizePack($request->user(), $input['pack']);
        $questions = QuizQuestionSelection::round(QuizQuestionSelection::pool($input['pack']), (int) $input['count'],
            $input['difficulty'] ?? QuizQuestionSelection::DEFAULT_PRESET);

        abort_if($questions->count() < (int) $input['count'], 503, 'There are too few questions in this pack.');

        return $questions->map(fn (array $question) => [
            'id' => $question['id'],
            'prompt' => $question['prompt'],
            'options' => $question['options'],
            'correctIndex' => $question['answer'],
            'fact' => $question['fact'],
            'difficulty' => QuizQuestionSelection::difficulty($question),
        ])->all();
    }

    public function start(Request $request, Foot90Pro $pro): array
    {
        $input = $request->validate([
            'id' => ['required', 'uuid'],
            'mode' => ['required', Rule::in(['solo', 'daily', 'rush', 'whoami'])],
            'pack' => ['required', Rule::in(Question::PACKS)],
            'count' => ['required', 'integer', Rule::in([10, 15, 20])],
            'seconds' => ['sometimes', 'required', 'integer', 'prohibited_if:mode,daily', Rule::in(QuizMatch::ANSWER_TIMES)],
            'difficulty' => ['exclude_if:mode,daily', 'sometimes', 'required', Rule::in(array_keys(QuizQuestionSelection::PRESETS))],
        ]);
        $mode = $input['mode'];
        $date = $mode === 'daily' ? self::today()->toDateString() : null;
        $pack = $mode === 'solo' ? $input['pack'] : 'europe';
        $seconds = isset($input['seconds']) ? (int) $input['seconds'] : null;
        $count = match ($mode) {
            'rush' => 5,
            'solo' => (int) $input['count'],
            default => 10,
        };

        if ($pack !== 'europe') {
            $existing = QuizMatch::where('user_id', $request->user()->id)->find($input['id']);
            if ($existing) {
                return $existing->snapshot();
            }
            $pro->authorizePack($request->user(), $pack);
        }

        return DB::transaction(function () use ($request, $input, $mode, $date, $pack, $count, $seconds) {
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            $matches = QuizMatch::where('user_id', $user->id);
            $existing = (clone $matches)->find($input['id']);
            $existing ??= $date === null ? null : $matches->where('daily_date', $date)->first();
            if ($existing) {
                return $existing->snapshot();
            }

            $questions = $date === null
                ? QuizQuestionSelection::round(QuizQuestionSelection::pool($pack, $mode === 'whoami'), $count,
                    $input['difficulty'] ?? QuizQuestionSelection::DEFAULT_PRESET)
                : DailyQuizPlan::forDay($date);
            abort_if($questions === null, 409, 'Today’s Daily Challenge has not been published yet.');
            abort_if($questions->count() < $count, 503, 'There are too few questions in this pack.');

            return QuizMatch::create([
                'id' => $input['id'],
                'user_id' => $user->id,
                'mode' => $mode,
                'pack' => $pack,
                'daily_date' => $date,
                'questions' => $questions->values()->all(),
                'answers' => [],
                'position' => 0,
                'extra_clues' => 0,
                'xp' => 0,
                'correct' => 0,
                'question_count' => $count,
                'answer_seconds' => $seconds,
                'deadline' => now()->addSeconds($seconds ?? QuizMatch::seconds($mode)),
            ])->snapshot();
        }, 3);
    }

    public function advance(Request $request, string $id, string $action): array
    {
        $rules = match ($action) {
            'answer' => ['choice' => ['present', 'nullable', 'integer', 'between:0,3']],
            'clue' => ['shown' => ['required', 'integer', 'min:1', 'max:4']],
            default => [],
        };
        $input = $request->validate(['position' => ['required', 'integer', 'min:0'], ...$rules]);

        return DB::transaction(function () use ($request, $id, $action, $input) {
            $match = QuizMatch::where('user_id', $request->user()->id)->lockForUpdate()->findOrFail($id);
            if ($match->finished_at !== null || $match->position !== (int) $input['position']) {
                return $match->snapshot();
            }

            match ($action) {
                'answer' => $this->answer($match, $input['choice'] === null ? null : (int) $input['choice']),
                'clue' => $this->revealClue($match, (int) $input['shown']),
                'next' => $this->next($match),
            };
            if ($match->isDirty()) {
                $match->save();
            }

            return $match->snapshot();
        }, 3);
    }

    private function answer(QuizMatch $match, ?int $choice): void
    {
        $answers = $match->answers;
        if (isset($answers[$match->position])) {
            return;
        }

        $remainingMs = max(0, $match->deadline->getTimestampMs() - now()->getTimestampMs());
        $choice = $remainingMs === 0 ? null : $choice;
        $correct = $choice === $match->questions[$match->position]['answer'];
        $combo = $correct ? 1 + ($answers[$match->position - 1]['combo'] ?? 0) : 0;
        $earned = $correct ? QuizScoring::correctAnswer($remainingMs, $match->answerTime(), $combo)
            : ($choice === null ? 0 : QuizScoring::INCORRECT);
        $match->xp = $match->earnedXp() + $earned;
        $answers[] = ['choice' => $choice, 'combo' => $combo, 'xp' => $earned, 'day' => self::today()->toDateString()];
        $match->answers = $answers;
        $match->correct += (int) $correct;
        if ($match->position === $match->question_count - 1) {
            $match->finished_at = now();
        }
    }

    private function next(QuizMatch $match): void
    {
        abort_unless(isset($match->answers[$match->position]), 409, 'Answer this question first.');

        $match->position++;
        $match->extra_clues = 0;
        $match->deadline = now()->addSeconds($match->answerTime());
    }

    private function revealClue(QuizMatch $match, int $shown): void
    {
        $clues = $match->questions[$match->position]['clues'] ?? [];
        if (! isset($match->answers[$match->position]) && $match->deadline->isFuture() &&
            $shown === $match->extra_clues + 1 && $shown < count($clues)) {
            $match->extra_clues++;
        }
    }
}
