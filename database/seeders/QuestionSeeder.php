<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class QuestionSeeder extends Seeder
{
    protected const CATALOGUE = 'questions.json';

    public function run(): void
    {
        $questions = json_decode(file_get_contents(__DIR__.'/'.static::CATALOGUE), true, flags: JSON_THROW_ON_ERROR);
        $rows = array_map(fn (array $question) => [
            'id' => $question['id'],
            'pack' => $question['pack'],
            'has_clues' => ! empty($question['clues']),
            'content' => json_encode($question, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ], $questions);

        DB::transaction(function () use ($rows) {
            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table('questions')->upsert($chunk, ['id'], ['pack', 'has_clues', 'content']);
            }
        });
    }
}
