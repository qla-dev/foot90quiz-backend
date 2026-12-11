<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    private const COVERS = [
        '2026-12-13' => 'matchday-2-modric.jpg',
        '2026-12-14' => 'matchday-3-kaka.jpg',
    ];

    public function up(): void
    {
        DB::transaction(function () {
            foreach (self::COVERS as $day => $file) {
                $round = DB::table('daily_quiz_plans')->where('day', $day)
                    ->whereNotNull('questions')->whereNull('cover_path');
                if ($round->lockForUpdate()->first() === null) {
                    continue;
                }

                $source = resource_path('daily-covers/'.$file);
                $path = $this->coverPath($source);
                $contents = file_get_contents($source);
                if ($contents === false || ! Storage::disk('local')->put($path, $contents)) {
                    throw new RuntimeException("Could not store the Daily Challenge cover for {$day}.");
                }

                $round->update(['cover_path' => $path]);
            }
        });
    }

    public function down(): void
    {
        foreach (self::COVERS as $day => $file) {
            DB::table('daily_quiz_plans')->where('day', $day)
                ->where('cover_path', $this->coverPath(resource_path('daily-covers/'.$file)))
                ->update(['cover_path' => null]);
        }
    }

    private function coverPath(string $source): string
    {
        $hash = sha1_file($source);
        if ($hash === false) {
            throw new RuntimeException("Could not read the Daily Challenge cover {$source}.");
        }

        return "daily-covers/{$hash}.jpg";
    }
};
