<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_quiz_plans', function (Blueprint $table) {
            $table->date('day')->primary();
            $table->json('difficulty_order')->nullable();
            $table->json('questions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_quiz_plans');
    }
};
