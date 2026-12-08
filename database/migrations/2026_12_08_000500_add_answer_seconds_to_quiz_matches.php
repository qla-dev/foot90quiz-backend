<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quiz_matches', function (Blueprint $table) {
            $table->unsignedTinyInteger('answer_seconds')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('quiz_matches', function (Blueprint $table) {
            $table->dropColumn('answer_seconds');
        });
    }
};
