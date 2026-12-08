<?php

namespace Tests\Feature;

use App\EnglishGalaxy\DictionaryExport;
use App\EnglishGalaxy\Recordings;
use App\EnglishGalaxy\WordImporter;
use App\Models\User;
use App\Models\Word;
use Database\Seeders\StarterWordSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class EnglishGalaxyTransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_reviewed_transfer_archives_old_words_and_preserves_every_identity_and_study_record(): void
    {
        Storage::fake('local');
        Http::fake();
        $this->seed(StarterWordSeeder::class);
        $owner = User::factory()->create();
        $manual = $owner->personalWords()->create(['english' => 'handmade', 'russian' => 'ручная']);
        $old = Word::shared()->where('english', 'table')->sole();
        $new = $owner->personalWords()->create(['english' => 'table', 'russian' => 'стол', 'ipa' => '[teɪbl]']);
        $higher = $owner->personalWords()->create(['english' => 'likewise', 'russian' => 'аналогично']);
        $batch = (string) Str::ulid();
        $url = route('personal-word-audio', [$new->id, $batch, 'en-US'], absolute: false);
        $source = Recordings::GATEWAY.'/storage/123/table.mp3';
        $new->update(['audio' => ['en-US' => ['url' => $url, 'source' => $source]]]);
        $disk = Storage::disk('local');
        $disk->put(Recordings::path($new->id, $batch, 'en-US'), 'saved recording');

        $this->actingAs($owner)->postJson('/api/study-words', ['word_ids' => [$old->id, $new->id]])->assertOk();
        $packet = $this->postJson('/api/study-sessions', ['mode' => 'en'])->assertCreated()->json();
        $learning = $owner->wordProgress()->where('word_id', $new->id)->sole();
        $learning->forceFill(['shown_count' => 9, 'learned_at' => now(), 'answers' => ['en_ru' => ['correct' => 4]]])->save();
        $completion = ['reason' => 'early', 'presentations' => []];
        $summary = $this->postJson("/api/study-sessions/{$packet['id']}/completion", $completion)->assertOk()->json();
        $before = $learning->fresh()->getRawOriginal();
        $history = $owner->studySessions()->sole()->getRawOriginal();

        DB::table(WordImporter::LEGACY_LINKS)->insert([
            ['user_id' => $owner->id, 'word_id' => $new->id, 'english_galaxy_id' => 11],
            ['user_id' => $owner->id, 'word_id' => $higher->id, 'english_galaxy_id' => 12],
        ]);
        $path = app(DictionaryExport::class)->save([
            ['id' => 11, 'word' => 'table', 'translation' => 'стол', 'level' => 1, 'audio' => [['url' => $source, 'accent' => 'en-am']]],
            ['id' => 12, 'word' => 'likewise', 'translation' => 'аналогично', 'level' => 7],
        ], []);
        $options = ['--from-export' => $disk->path($path)];
        $this->artisan('english-galaxy:transfer-catalog', $options)->assertSuccessful();
        $folder = $disk->directories('english-galaxy/transfers')[0];
        $plan = $disk->json($folder.'/plan.json');
        $this->assertSame([$new->id, $higher->id], array_column($plan['transfer'], 'word_id'));
        $this->assertContains($old->id, $plan['archive']);
        $this->assertNotContains($manual->id, $plan['archive']);
        $this->assertFalse($old->fresh()->trashed());
        $this->assertSame($owner->id, $new->fresh()->owner_id);
        $disk->assertExists($folder.'/backup.json');

        $this->artisan('english-galaxy:transfer-catalog', $options + ['--apply' => $disk->path($folder.'/plan.json')])->assertSuccessful();
        $this->assertTrue($old->fresh()->trashed());
        $this->assertNull($new->fresh()->owner_id);
        $this->assertSame('A0', $new->fresh()->level);
        $this->assertSame('C2', $higher->fresh()->level);
        $this->assertSame($url, $new->fresh()->audio['en-US']['url']);
        $this->assertSame($before, $learning->fresh()->getRawOriginal());
        $this->assertSame($history, $owner->studySessions()->sole()->getRawOriginal());
        $this->assertSame(2, $owner->wordProgress()->count());
        $this->getJson('/api/words?search=table')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $new->id)->assertJsonPath('data.0.status', 'learned');
        $this->getJson('/api/words?source=mine')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $manual->id);
        $this->getJson('/api/study-words')->assertOk()->assertJsonPath('active_count', 0)->assertJsonPath('learned_count', 1);
        $this->postJson("/api/study-sessions/{$packet['id']}/completion", $completion)->assertOk()->assertExactJson($summary);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'audio/mpeg');

        $this->artisan('english-galaxy:sync', $options + ['--apply' => true])
            ->expectsOutput('Добавлено слов: 0. Скачано дорожек: 0.')->assertSuccessful();
        Http::assertNothingSent();
    }
}
