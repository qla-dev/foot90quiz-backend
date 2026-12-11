<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class QuizScoring
{
    public const CORRECT = 1;

    public const LEGACY_CORRECT = 2;

    public const WIN = 5;

    public static function correctAnswer(int $remainingMs, int $seconds, int $combo): int
    {
        return self::CORRECT + (int) ($remainingMs >= $seconds * 500) + (int) ($combo >= 3);
    }

    public static function totals(?int $userId = null): Builder
    {
        $solo = DB::table('quiz_matches')->selectRaw('user_id, COALESCE(xp, correct * ?) AS xp', [self::LEGACY_CORRECT]);
        if ($userId === null) {
            $solo->where('offline', false);
        }
        $live = DB::table('quiz_live_answers')->where('visible_after', '<=', now())->select('user_id', 'xp');
        $wins = DB::table('quiz_live_wins')->select('user_id', 'xp');
        if ($userId !== null) {
            foreach ([$solo, $live, $wins] as $query) {
                $query->where('user_id', $userId);
            }
        }
        $answers = $solo->unionAll($live)->unionAll($wins);

        return DB::query()->fromSub($answers, 'quiz_xp')->selectRaw('user_id, SUM(xp) AS score')->groupBy('user_id');
    }
}
