<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quiz_social_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 12);
            $table->char('subject_hash', 64);
            $table->unique(['provider', 'subject_hash']);
            $table->unique(['user_id', 'provider']);
        });

        Schema::create('quiz_social_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('session_id');
            $table->string('provider', 12);
            $table->boolean('native');
            $table->char('state_hash', 64)->unique();
            $table->char('ticket_hash', 64)->unique();
            $table->char('nonce', 64);
            $table->char('verifier', 64);
            $table->string('status', 12)->default('pending');
            $table->char('subject_hash', 64)->nullable();
            $table->text('sealed_token')->nullable();
            $table->boolean('switched_account')->default(false);
            $table->timestamp('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quiz_social_attempts');
        Schema::dropIfExists('quiz_social_identities');
    }
};
