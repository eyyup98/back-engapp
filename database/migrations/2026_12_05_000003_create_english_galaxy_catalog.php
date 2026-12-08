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
            $table->unsignedBigInteger('english_galaxy_id')->nullable()->unique();
            // Catalog imports use the external ID. Personal cards still restore by the same pair.
            $table->unsignedBigInteger('catalog_scope')->nullable()->virtualAs(
                'case when owner_id is null and (deleted_at is not null or english_galaxy_id is not null) then null else coalesce(owner_id, 0) end'
            );
            $table->unique(['catalog_scope', 'english', 'russian'], 'words_catalog_pair_unique');
            $table->dropUnique('words_scope_pair_unique');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->text('english_galaxy_token')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('words')->whereNotNull('english_galaxy_id')->exists()) {
            throw new RuntimeException('Cannot roll back the English Galaxy catalog while imported shared cards exist.');
        }

        Schema::table('words', function (Blueprint $table) {
            $table->unique(['owner_scope', 'english', 'russian'], 'words_scope_pair_unique');
            $table->dropUnique('words_catalog_pair_unique');
            $table->dropColumn('catalog_scope');
        });

        Schema::table('words', function (Blueprint $table) {
            $table->dropUnique(['english_galaxy_id']);
            $table->dropColumn('english_galaxy_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('english_galaxy_token');
        });

    }
};
