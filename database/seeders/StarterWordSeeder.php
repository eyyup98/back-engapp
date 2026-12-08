<?php

namespace Database\Seeders;

use App\Models\Word;
use Illuminate\Database\Seeder;

class StarterWordSeeder extends Seeder
{
    public function run(): void
    {
        if (Word::shared()->withTrashed()->whereNotNull('english_galaxy_id')->exists()) {
            return;
        }

        $words = json_decode(file_get_contents(__DIR__.'/data/starter-words.json'), true, flags: JSON_THROW_ON_ERROR);

        foreach ($words as $word) {
            Word::shared()->updateOrCreate([
                'english' => $word['english'],
                'russian' => $word['russian'],
            ], $word);
        }
    }
}
