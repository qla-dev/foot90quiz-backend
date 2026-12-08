<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quiz_live_correct_answers', function (Blueprint $table) {
            $table->uuid('room_id');
            $table->unsignedTinyInteger('position');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->timestamp('visible_after');
            $table->primary(['room_id', 'position', 'user_id']);
            $table->index(['user_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quiz_live_correct_answers');
    }
};
