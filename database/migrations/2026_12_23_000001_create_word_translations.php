<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('word_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('word_id')->constrained()->cascadeOnDelete();
            $table->string('russian');
            $table->unsignedInteger('position');
            $table->unique(['word_id', 'position']);
            $table->unique(['word_id', 'russian']);
        });
        DB::table('word_translations')->insertUsing(
            ['word_id', 'russian', 'position'],
            DB::table('words')->select('id', 'russian')->selectRaw('0')->orderBy('id'),
        );
        Schema::table('user_word_progress', function (Blueprint $table) {
            $table->unsignedBigInteger('translation_id')->nullable();
        });
        DB::table('user_word_progress')->update([
            'translation_id' => DB::table('word_translations')->select('id')
                ->whereColumn('word_id', 'user_word_progress.word_id')->where('position', 0),
        ]);
        Schema::table('user_word_progress', function (Blueprint $table) {
            $table->unsignedBigInteger('translation_id')->change();
            $table->dropUnique(['user_id', 'word_id']);
            $table->foreign('translation_id')->references('id')->on('word_translations')->cascadeOnDelete();
            $table->unique(['user_id', 'translation_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('word_translations')->where('position', '>', 0)->exists()) {
            throw new RuntimeException('Additional translations must be preserved.');
        }
        Schema::table('user_word_progress', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'translation_id']);
            $table->dropForeign(['translation_id']);
            $table->dropColumn('translation_id');
            $table->unique(['user_id', 'word_id']);
        });
        Schema::dropIfExists('word_translations');
    }
};
