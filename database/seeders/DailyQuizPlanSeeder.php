<?php

namespace Database\Seeders;

use App\Services\DailyQuizPlan;
use App\Services\StreakProgress;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DailyQuizPlanSeeder extends Seeder
{
    public static function rounds(): array
    {
        return json_decode(file_get_contents(__DIR__.'/daily-rounds.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function run(): void
    {
        $today = StreakProgress::day()->toDateString();
        DB::transaction(function () use ($today) {
            foreach (self::rounds() as $day => $questions) {
                $current = DailyQuizPlan::forDay($day);
                if ($day >= $today && ($current === null || ! DailyQuizPlan::isOriginal($current))) {
                    DailyQuizPlan::publish($day, $questions, replacePackRound: true);
                }
            }
        }, 3);
    }
}
