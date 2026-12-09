<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quiz_matches', fn (Blueprint $table) => $table->unsignedInteger('xp')->nullable());
        Schema::rename('quiz_live_correct_answers', 'quiz_live_answers');
        Schema::table('quiz_live_answers', function (Blueprint $table) {
            $table->unsignedTinyInteger('xp')->default(2);
            $table->boolean('is_correct')->default(true);
        });
        Schema::create('quiz_live_wins', function (Blueprint $table) {
            $table->uuid('room_id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedTinyInteger('xp');
            $table->index(['user_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quiz_live_wins');
        DB::table('quiz_live_answers')->where('is_correct', false)->delete();
        Schema::table('quiz_live_answers', fn (Blueprint $table) => $table->dropColumn(['xp', 'is_correct']));
        Schema::rename('quiz_live_answers', 'quiz_live_correct_answers');
        Schema::table('quiz_matches', fn (Blueprint $table) => $table->dropColumn('xp'));
    }
};
