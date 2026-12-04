<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Word;
use Database\Seeders\StarterWordSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DictionaryImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_repeated_import_preserves_headword_ids_and_progress(): void
    {
        $user = User::factory()->create();
        $personalHouse = $user->personalWords()->create(['english' => 'house', 'russian' => 'дом']);
        $personalNeighbour = $user->personalWords()->create(['english' => 'neighbour', 'russian' => 'сосед']);
        $personalProgress = $user->wordProgress()->create(['word_id' => $personalNeighbour->id]);

        $this->seed(StarterWordSeeder::class);
        $existing = Word::shared()->where('english', 'house')->sole();
        $fish = Word::shared()->where('english', 'fish')->sole();
        $this->assertNull($personalHouse->fresh()->ipa);
        $progress = $user->wordProgress()->create(['word_id' => $existing->id]);
        $progress->forceFill(['shown_count' => 3, 'learned_at' => now()])->save();

        $file = tempnam(sys_get_temp_dir(), 'engapp-dictionary-');
        file_put_contents($file, implode(PHP_EOL, [
            $this->row('HOUSE', 'здание'),
            json_encode($fish->only($fish->getFillable()), JSON_THROW_ON_ERROR),
            $this->row('neighbour', 'сосед'),
        ]).PHP_EOL);

        try {
            $this->artisan('engapp:words:import', ['file' => $file])
                ->expectsOutput('1 words added, 2 existing headwords kept.')
                ->assertSuccessful();
            $newId = Word::shared()->where('english', 'neighbour')->sole()->id;

            $this->artisan('engapp:words:import', ['file' => $file])
                ->expectsOutput('0 words added, 3 existing headwords kept.')
                ->assertSuccessful();

            $this->assertDatabaseCount('words', 23);
            $this->assertSame($existing->russian, $existing->fresh()->russian);
            $this->assertSame($newId, Word::shared()->where('english', 'neighbour')->sole()->id);
            $this->assertSame($personalNeighbour->id, $personalProgress->fresh()->word_id);
            $this->assertNull($personalNeighbour->fresh()->ipa);
            $this->assertSame($existing->id, $progress->fresh()->word_id);
            $this->assertSame(3, (int) $progress->fresh()->shown_count);
            $this->assertNotNull($progress->fresh()->learned_at);
        } finally {
            unlink($file);
        }
    }

    public function test_a_duplicate_in_the_input_is_rejected_before_writing(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'engapp-dictionary-');
        file_put_contents($file, $this->row('neighbour', 'сосед').PHP_EOL.$this->row('NEIGHBOUR', 'соседка').PHP_EOL);

        try {
            $this->artisan('engapp:words:import', ['file' => $file])
                ->expectsOutput('Line 2 repeats an English headword.')
                ->assertFailed();
            $this->assertDatabaseCount('words', 0);
        } finally {
            unlink($file);
        }
    }

    private function row(string $english, string $russian): string
    {
        return json_encode([
            'english' => $english,
            'russian' => $russian,
            'ipa' => '/ˈneɪbə/',
            'level' => 'A2',
            'frequency_rank' => 1500,
            'part_of_speech' => 'noun',
        ], JSON_THROW_ON_ERROR);
    }
}
