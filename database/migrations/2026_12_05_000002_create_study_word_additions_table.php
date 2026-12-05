<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('study_word_additions', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('request_id');
            $table->char('request_hash', 64);
            $table->json('added_word_ids');
            $table->primary(['user_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('study_word_additions');
    }
};
