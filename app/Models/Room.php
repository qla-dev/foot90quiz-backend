<?php

namespace App\Models;

use App\Services\QuizScoring;
use App\Services\RoomRealtime;
use Illuminate\Database\Eloquent\Model;

class Room extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'players' => 'array',
            'questions' => 'array',
            'answers' => 'array',
            'deadline' => 'immutable_datetime',
        ];
    }

    public function phaseNow(): string
    {
        if ($this->phase === 'playing' && ($this->deadline->isPast() ||
                count(array_intersect_key($this->answers, $this->players)) >= count($this->players))) {
            return 'review';
        }

        return $this->phase;
    }

    public static function playerXp(array $player): int
    {
        return $player['xp'] ?? $player['score'] * QuizScoring::LEGACY_CORRECT;
    }

    public function snapshot(int $playerId): array
    {
        $phase = $this->phaseNow();
        $question = $this->questions[$this->position] ?? null;
        $visible = in_array($phase, ['playing', 'review'], true);

        return [
            'code' => $this->code,
            'realtime' => RoomRealtime::forRoom($this),
            'host' => $this->host_id === $playerId,
            'phase' => $phase,
            'position' => $this->position,
            'count' => count($this->questions),
            'remainingMs' => $phase === 'playing' ? max(0, $this->deadline->getTimestampMs() - now()->getTimestampMs()) : 0,
            'players' => collect($this->players)->map(fn ($player, $id) => [
                'id' => (int) $id,
                'name' => $player['name'],
                'score' => self::playerXp($player) - ($phase === 'playing' && isset($this->answers[$id])
                    ? ($player['lastXp'] ?? ($this->answers[$id] === $question['answer'] ? QuizScoring::LEGACY_CORRECT : 0)) : 0),
                'winBonus' => $player['winBonus'] ?? 0,
                'host' => (int) $id === $this->host_id,
            ])->values()->all(),
            'choice' => $this->answers[$playerId] ?? null,
            'question' => $visible ? [
                'prompt' => $question['prompt'],
                'options' => $question['options'],
                'correctIndex' => $phase === 'review' ? $question['answer'] : null,
                'fact' => $phase === 'review' ? $question['fact'] : null,
            ] : null,
        ];
    }
}
