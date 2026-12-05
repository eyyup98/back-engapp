<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('english_galaxy_word_links', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('english_galaxy_id');
            $table->foreignId('word_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'english_galaxy_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('english_galaxy_word_links');
    }
};
