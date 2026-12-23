<?php

namespace Tests\Feature;

use App\EnglishGalaxy\DictionaryClient;
use App\Models\StudySession;
use App\Models\User;
use App\Models\Word;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WordTranslationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmed_translations_share_a_card_but_have_independent_progress_and_legacy_history(): void
    {
        [$owner, $new, $other] = User::factory()->count(3)->create();
        config(['services.english_galaxy.sync_user_id' => $owner->id, 'services.english_galaxy.audio_directory' => null]);
        $word = new Word(['english' => 'keep', 'russian' => 'держать', 'level' => 'A0', 'audio' => ['en-GB' => ['url' => 'https://example.test/keep.mp3']]]);
        $word->english_galaxy_id = 26829;
        $word->save();
        foreach (['cat', 'dog', 'bird', 'house', 'boat'] as $name) {
            Word::create(['english' => $name, 'russian' => 'перевод '.$name, 'level' => 'A1']);
        }
        $primary = $word->translations()->sole();
        $progress = $owner->wordProgress()->create(['word_id' => $word->id]);
        $progress->forceFill(['learned_at' => now()->subDays(3), 'next_review_at' => now()->addDay(), 'shown_count' => 4])->save();
        $before = $progress->fresh()->getRawOriginal();
        $replay = ['catalog' => ['section' => 'A0', 'status' => 'learned'], 'word_limit' => 1, 'mode' => 'en'];
        $legacy = $this->actingAs($owner)->postJson('/api/study-sessions', $replay)->assertCreated()->json();
        unset($legacy['cards'][0]['translation_id']);
        StudySession::findOrFail($legacy['id'])->forceFill(['cards' => $legacy['cards']])->save();

        $url = "/api/words/{$word->id}/translations";
        $this->actingAs($other)->postJson($url, ['russian' => 'хранить'])->assertForbidden();
        $extra = $this->actingAs($owner)->postJson($url, ['russian' => 'хранить'])->assertOk()->json('translation_id');
        $this->postJson($url, ['russian' => '  хранить  '])->assertOk()->assertJsonPath('translation_id', $extra);
        $this->assertSame($before, $progress->fresh()->getRawOriginal());
        $this->assertCount(2, $word->translations()->get());
        $this->getJson('/api/words?search=keep')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.translations.0.status', 'learned')->assertJsonPath('data.0.translations.1.status', 'new');
        $this->getJson('/api/words?search=keep&status=new')->assertOk()->assertJsonPath('data.0.russian', 'хранить');
        $this->getJson('/api/words?search=keep&status=learned')->assertOk()->assertJsonPath('data.0.russian', 'держать');
        $this->actingAs($new)->getJson('/api/words?search=keep&status=new')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.translations.0.status', 'new')->assertJsonPath('data.0.translations.1.status', 'new');
        $this->getJson('/api/study-words')->assertOk()->assertJsonPath('new_count', 7);
        $automatic = ['catalog' => ['section' => 'A0', 'status' => 'new'], 'word_limit' => 1, 'mode' => 'ru'];
        $this->postJson('/api/study-sessions', $automatic)->assertCreated()->assertJsonPath('cards.0.translation_id', $primary->id);
        $this->postJson('/api/study-sessions', $automatic)->assertCreated()->assertJsonPath('cards.0.translation_id', $extra);

        $this->actingAs($owner)->patchJson('/api/study-settings', [
            'methods' => ['ru_card', 'en_card', 'listening', 'spelling'], 'accent' => 'en-GB',
        ])->assertOk();
        $packet = $this->postJson('/api/study-sessions', ['catalog' => [
            'section' => 'A0', 'status' => 'new', 'selected_translation_ids' => [$extra],
        ], 'word_limit' => 1])->assertCreated()->assertJsonCount(4, 'cards')->json();
        foreach ($packet['cards'] as $card) {
            $this->assertSame($extra, $card['translation_id']);
            $this->assertSame($word->id, $card['word']['id']);
            if (in_array($card['method'], ['ru_card', 'spelling'], true)) {
                $this->assertSame('хранить', $card['prompt']);
            } else {
                $this->assertSame('держать, хранить', collect($card['options'])->sole('id', $word->id)['text']);
            }
        }
        $extraProgress = $owner->wordProgress()->where('translation_id', $extra)->sole();
        $this->assertNull($extraProgress->learned_at);
        $this->assertSame($before, $progress->fresh()->getRawOriginal());
        $shown = now()->toISOString();
        $completion = ['reason' => 'early', 'presentations' => [[
            'card_id' => $legacy['cards'][0]['id'], 'shown_at' => $shown,
            'answer' => ['option_id' => $word->id, 'at' => $shown],
        ]]];
        $this->postJson("/api/study-sessions/{$legacy['id']}/completion", $completion)->assertOk();
        $this->postJson("/api/study-sessions/{$legacy['id']}/completion", $completion)->assertOk();
        $this->assertSame(5, $progress->fresh()->shown_count);
        $this->assertSame(0, $extraProgress->fresh()->shown_count);
        $done = ['reason' => 'completed', 'presentations' => [[
            'card_id' => $packet['cards'][0]['id'], 'shown_at' => $shown,
            'action' => ['type' => 'learned', 'at' => $shown],
        ]]];
        $this->postJson("/api/study-sessions/{$packet['id']}/completion", $done)->assertOk();
        $this->postJson("/api/study-sessions/{$packet['id']}/completion", $done)->assertOk();
        $this->assertNotNull($extraProgress->fresh()->learned_at);
        $this->assertSame(1, $extraProgress->fresh()->shown_count);
        $this->assertSame(5, $progress->fresh()->shown_count);
        $this->getJson('/api/study-statistics')->assertOk()->assertJsonPath('words.total', 2);

        Storage::fake('local');
        Http::fake([DictionaryClient::URL => Http::response([
            'pagination' => ['total' => 1, 'currentPage' => 1, 'lastPage' => 1],
            'words' => [['id' => 26829, 'word' => 'keep', 'translation' => 'держать',
                'translations' => ['держать', 'хранить', 'содержать'], 'level' => 1]],
        ])]);
        $this->artisan('english-galaxy:sync', ['--apply' => true, '--prompt-token' => true])
            ->expectsQuestion('Токен сессии English Galaxy', 'test-session-token')->assertSuccessful();
        $this->assertSame([$primary->id, $extra], $word->translations()->pluck('id')->all());
        $this->assertSame(1, Word::where('english_galaxy_id', 26829)->count());
        $this->assertNotNull($extraProgress->fresh()->learned_at);

        $review = $this->postJson('/api/study-sessions', ['catalog' => [
            'section' => 'A0', 'status' => 'learned', 'selected_translation_ids' => [$extra],
        ], 'word_limit' => 1])->assertCreated()->assertJsonPath('cards.0.translation_id', $extra)->json();
        $later = now()->addSecond()->toISOString();
        $this->postJson("/api/study-sessions/{$review['id']}/completion", [
            'reason' => 'completed', 'presentations' => [[
                'card_id' => $review['cards'][0]['id'], 'shown_at' => $later,
                'action' => ['type' => 'relearn', 'at' => $later],
            ]],
        ])->assertOk()->assertJsonPath('relearning', 1);
        $this->assertNull($extraProgress->fresh()->learned_at);
        $this->assertNotNull($progress->fresh()->learned_at);
    }

    public function test_automatic_learning_selects_one_value_per_word_by_history_and_manual_selection_takes_priority(): void
    {
        $user = User::factory()->create();
        $word = Word::create(['english' => 'keep', 'russian' => 'держать', 'level' => 'A0']);
        $primary = $word->translations()->sole();
        $extra = $word->translations()->create(['russian' => 'хранить', 'position' => 1]);
        $first = $user->wordProgress()->create(['word_id' => $word->id]);
        $first->forceFill(['shown_count' => 5, 'last_shown_at' => now()->subDays(3)])->save();
        $second = $user->wordProgress()->create(['word_id' => $word->id, 'translation_id' => $extra->id]);
        $user->forceFill(['study_settings' => ['methods' => ['spelling'], 'accent' => 'en-GB']])->save();
        $this->actingAs($user);
        $input = ['catalog' => ['section' => 'A0', 'status' => 'learning'], 'word_limit' => 10];
        $this->postJson('/api/study-sessions/preview', $input)->assertOk()->assertJsonPath('word_count', 1);
        $this->postJson('/api/study-sessions', $input)->assertCreated()->assertJsonCount(1, 'cards')
            ->assertJsonPath('cards.0.translation_id', $extra->id);
        $second->forceFill(['shown_count' => 5, 'last_shown_at' => now()->subDay()])->save();
        $this->postJson('/api/study-sessions', $input)->assertCreated()->assertJsonPath('cards.0.translation_id', $primary->id);
        $input['catalog']['selected_translation_ids'] = [$extra->id];
        $this->postJson('/api/study-sessions', $input)->assertCreated()->assertJsonPath('cards.0.translation_id', $extra->id);
    }
}
