<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('words', function (Blueprint $table) {
            $table->foreignId('owner_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->softDeletes();
            $table->string('ipa')->nullable()->change();
            $table->string('level', 2)->nullable()->change();
            $table->unsignedInteger('frequency_rank')->nullable()->change();
            $table->string('part_of_speech', 32)->nullable()->change();
        });

        Schema::table('words', function (Blueprint $table) {
            // MySQL permits repeated NULLs in unique indexes. Shared words use scope 0.
            $table->unsignedBigInteger('owner_scope')->virtualAs('coalesce(owner_id, 0)');
            $table->unique(['owner_scope', 'english', 'russian'], 'words_scope_pair_unique');
            $table->dropUnique(['english', 'russian']);
        });
    }

    public function down(): void
    {
        if (DB::table('words')->whereNotNull('owner_id')->exists()) {
            throw new RuntimeException('Cannot roll back personal words while personal cards exist.');
        }

        Schema::table('words', function (Blueprint $table) {
            $table->unique(['english', 'russian']);
            $table->dropUnique('words_scope_pair_unique');
        });

        Schema::table('words', function (Blueprint $table) {
            $table->dropColumn('owner_scope');
        });

        Schema::table('words', function (Blueprint $table) {
            $table->dropConstrainedForeignId('owner_id');
            $table->dropSoftDeletes();
            $table->string('ipa')->change();
            $table->string('level', 2)->change();
            $table->unsignedInteger('frequency_rank')->change();
            $table->string('part_of_speech', 32)->change();
        });
    }
};
