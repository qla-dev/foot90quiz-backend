<?php

namespace Database\Seeders;

use App\Services\DailyQuizPlan;
use App\Services\StreakProgress;
use Illuminate\Database\Seeder;

class DailyQuizPlanSeeder extends Seeder
{
    public const ROUNDS = [
        '2026-12-12' => ['u02', 'm07', 'p12', 'g06', 'xs040', 'm02', 'h05', 'r11', 's01', 'xp030'],
        '2026-12-13' => ['p08', 'd01', 'h06', 'g01', 'l01', 'u12', 'h02', 'm08', 'xp031', 'xc038'],
        '2026-12-14' => ['g05', 'n06', 'u05', 's03', 'c03', 'u07', 'l06', 'm09', 'r02', 'xs041'],
    ];

    public function run(): void
    {
        $today = StreakProgress::day()->toDateString();
        foreach (self::ROUNDS as $day => $ids) {
            if ($day >= $today && DailyQuizPlan::forDay($day) === null) {
                DailyQuizPlan::publish($day, $ids);
            }
        }
    }
}
