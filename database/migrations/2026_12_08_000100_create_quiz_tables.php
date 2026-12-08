<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('world_tokens')->default(3);
        });

        Schema::create('questions', function (Blueprint $table) {
            $table->string('id', 32)->primary();
            $table->string('pack', 12)->index();
            $table->boolean('has_clues');
            $table->json('content');
        });

        Schema::create('quiz_matches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('mode', 12);
            $table->string('pack', 12);
            $table->date('daily_date')->nullable();
            $table->json('questions');
            $table->json('answers');
            $table->unsignedTinyInteger('position')->default(0);
            $table->unsignedTinyInteger('extra_clues')->default(0);
            $table->unsignedInteger('points')->default(0);
            $table->unsignedTinyInteger('correct')->default(0);
            $table->unsignedTinyInteger('question_count');
            $table->timestamp('deadline');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'daily_date']);
            $table->index(['user_id', 'finished_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quiz_matches');
        Schema::dropIfExists('questions');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('world_tokens'));
    }
};
