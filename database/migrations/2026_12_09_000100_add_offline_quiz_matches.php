<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quiz_matches', fn (Blueprint $table) => $table->boolean('offline')->default(false));
    }

    public function down(): void
    {
        Schema::table('quiz_matches', fn (Blueprint $table) => $table->dropColumn('offline'));
    }
};
