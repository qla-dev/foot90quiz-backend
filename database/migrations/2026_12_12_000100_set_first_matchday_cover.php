<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    private const DAY = '2026-12-12';

    private const PATH = 'daily-covers/bb40707dafb97ff1139b92f1f90ac0dd2f83d937.jpg';

    public function up(): void
    {
        $round = DB::table('daily_quiz_plans')->where('day', self::DAY)
            ->whereNotNull('questions')->whereNull('cover_path');
        if (! $round->exists()) {
            return;
        }

        $contents = file_get_contents(resource_path('daily-covers/haaland-play.jpg'));
        if ($contents === false || sha1($contents) !== pathinfo(self::PATH, PATHINFO_FILENAME)
            || ! Storage::disk('local')->put(self::PATH, $contents)) {
            throw new RuntimeException('Could not store the Matchday 1 cover.');
        }
        $round->update(['cover_path' => self::PATH]);
    }

    public function down(): void
    {
        DB::table('daily_quiz_plans')->where('day', self::DAY)->where('cover_path', self::PATH)
            ->update(['cover_path' => null]);
    }
};
