<?php

namespace App\Models;

use App\Services\DailyQuizCover;
use App\Services\QuizQuestionSelection;
use App\Services\QuizScoring;
use Illuminate\Database\Eloquent\Model;

class QuizMatch extends Model
{
    public const ANSWER_TIMES = [12, 15, 30, 45, 60];

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'questions' => 'array',
            'answers' => 'array',
            'deadline' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'answer_seconds' => 'integer',
        ];
    }

    public static function seconds(string $mode): int
    {
        return match ($mode) {
            'rush' => 12,
            'whoami' => 45,
            default => 30,
        };
    }

    public function answerTime(): int
    {
        return $this->mode !== 'daily' && $this->answer_seconds !== null
            ? $this->answer_seconds
            : self::seconds($this->mode);
    }

    public function earnedXp(): int
    {
        return $this->xp ?? $this->correct * QuizScoring::LEGACY_CORRECT;
    }

    public function snapshot(): array
    {
        $question = $this->questions[$this->position];
        $answer = $this->answers[$this->position] ?? null;
        $clues = $question['clues'] ?? [];

        return [
            'id' => $this->id,
            'mode' => $this->mode,
            'dailyDate' => $this->daily_date,
            'dailyCover' => $this->daily_date !== null && $this->position === 0 ? DailyQuizCover::forDay($this->daily_date) : null,
            'position' => $this->position,
            'count' => $this->question_count,
            'points' => $this->earnedXp(),
            'correct' => $this->correct,
            'finished' => $this->finished_at !== null,
            'remainingMs' => max(0, $this->deadline->getTimestampMs() - now()->getTimestampMs()),
            'question' => [
                'id' => $question['id'],
                'prompt' => $question['prompt'],
                'options' => $question['options'],
                'category' => $question['cat'],
                'difficulty' => QuizQuestionSelection::difficulty($question),
                'image' => $question['image'] ?? null,
                'clues' => $answer === null ? array_slice($clues, 0, $this->extra_clues + 1) : $clues,
                'clueCount' => count($clues),
            ],
            'answer' => $answer === null ? null : [
                'choice' => $answer['choice'],
                'correctIndex' => $question['answer'],
                'fact' => $question['fact'],
            ],
        ];
    }
}
