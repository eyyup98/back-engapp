<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('words', function (Blueprint $table) {
            $table->id();
            $table->string('english');
            $table->string('russian');
            $table->string('ipa');
            $table->string('level', 2);
            $table->unsignedInteger('frequency_rank');
            $table->string('part_of_speech', 32);
            $table->string('topic', 64)->nullable();
            $table->json('alternate_answers')->nullable();
            $table->json('audio')->nullable();
            $table->timestamps();

            $table->unique(['english', 'russian']);
            $table->index('frequency_rank');
            $table->index(['level', 'frequency_rank']);
        });

        Schema::create('user_word_progress', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('word_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('shown_count')->default(0);
            $table->timestamp('last_shown_at')->nullable();
            $table->json('answers')->nullable();
            $table->timestamp('learned_at')->nullable();
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamp('next_review_at')->nullable();
            $table->unsignedInteger('review_step')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'word_id']);
            $table->index(['user_id', 'learned_at', 'next_review_at']);
        });

        Schema::create('study_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('mode', 8);
            $table->json('cards');
            $table->timestamp('completed_at')->nullable();
            $table->char('result_hash', 64)->nullable();
            $table->json('history')->nullable();
            $table->json('summary')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('study_sessions');
        Schema::dropIfExists('user_word_progress');
        Schema::dropIfExists('words');
    }
};
