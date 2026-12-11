<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class DailyQuizCover
{
    public static function forDay(string $day): ?string
    {
        return self::url(DB::table('daily_quiz_plans')->where('day', $day)->value('cover_path'));
    }

    public static function url(?string $path): ?string
    {
        return $path === null ? null : url('/backend/api/daily/covers/'.basename($path));
    }

    public static function defaultImage(string $day): string
    {
        if ($day === '2026-12-12') {
            return resource_path('daily-covers/haaland-play.jpg');
        }

        $images = [
            'ronaldo-play.jpg', 'mbappe-play.jpg', 'haaland-play.jpg', 'saka-arsenal-pack.jpg',
            'gvardiol-pack.jpg', 'vinicius-pack.jpg', 'lautaro-inter-pack.jpg', 'musiala-pack.jpg',
            'dembele-psg-pack.jpg', 'drogba-pack.jpg', 'yamal-pack.jpg',
        ];
        $offset = (int) CarbonImmutable::parse('2026-12-12', 'UTC')->diffInDays($day);
        $size = count($images);

        return resource_path('daily-covers/'.$images[(($offset % $size) + $size) % $size]);
    }
}
