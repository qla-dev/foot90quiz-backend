<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $ratings = [];
        foreach (['questions.json', 'league-questions.json'] as $catalogue) {
            foreach (json_decode(file_get_contents(database_path('seeders/'.$catalogue)), true, flags: JSON_THROW_ON_ERROR) as $question) {
                $ratings[$question['id']] = $question['difficulty'];
            }
        }

        DB::transaction(function () use ($ratings) {
            foreach (DB::table('questions')->lockForUpdate()->lazyById(100) as $question) {
                $content = json_decode($question->content, true, flags: JSON_THROW_ON_ERROR);
                if (in_array($content['difficulty'] ?? null, [1, 2, 3], true)) {
                    continue;
                }
                $content['difficulty'] = $ratings[$question->id] ?? 2;
                DB::table('questions')->where('id', $question->id)->update([
                    'content' => json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
            }
        });
    }
};
