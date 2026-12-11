<?php

use App\Services\DailyQuizPlan;
use App\Services\StreakProgress;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // The old offline catalog automatically froze up to 30 days of generated rounds.
        DB::table('daily_quiz_plans')
            ->where('day', '>=', DailyQuizPlan::CURATED_FROM)
            ->where('day', '>', StreakProgress::day()->toDateString())
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('quiz_matches')
                ->whereColumn('quiz_matches.daily_date', 'daily_quiz_plans.day'))
            ->delete();
    }

    public function down(): void
    {
        // Generated rounds are no longer published.
    }
};
