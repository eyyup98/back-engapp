<?php

namespace Tests\Feature;

use App\Models\StudySession;
use App\Models\User;
use App\Models\Word;
use App\Study\Spelling;
use Database\Seeders\StarterWordSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudyMethodsTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_belong_to_each_account_and_inherit_the_latest_legacy_mode(): void
    {
        [$first, $second] = User::factory()->count(2)->create();
        $first->studySessions()->create(['mode' => 'mixed', 'cards' => []]);
        $this->travel(1)->second();
        $first->studySessions()->create(['mode' => 'ru', 'cards' => []]);
        $second->studySessions()->create(['mode' => 'en', 'cards' => []]);
        $this->patchJson('/api/study-settings', ['methods' => [], 'accent' => 'en-US'])->assertUnauthorized();

        $this->actingAs($first)->getJson('/api/me')->assertOk()
            ->assertJsonPath('user.study_settings.methods', ['ru_card']);
        $settings = ['methods' => ['listening', 'spelling'], 'accent' => 'en-US'];
        $this->patchJson('/api/study-settings', $settings)->assertOk()
            ->assertExactJson(['study_settings' => $settings + ['tasks_per_word' => 'all', 'show_illustrations' => true]]);
        $this->patchJson('/api/study-settings', ['methods' => ['spelling', 'spelling'], 'accent' => 'en-CA'])
            ->assertUnprocessable()->assertJsonValidationErrors(['methods.0', 'methods.1', 'accent']);
        $this->getJson('/api/me')->assertJsonPath('user.study_settings.methods', $settings['methods'])
            ->assertJsonPath('user.study_settings.accent', $settings['accent']);
        $this->actingAs($second)->getJson('/api/me')->assertJsonPath('user.study_settings.methods', ['en_card']);
        $this->assertNull($second->fresh()->study_settings);

        $this->actingAs($first)->patchJson('/api/study-settings', ['methods' => [], 'accent' => 'en-GB'])->assertOk();
        $this->postJson('/api/study-sessions', [])->assertUnprocessable()->assertJsonValidationErrors(['methods']);
    }

    public function test_ten_words_produce_forty_saved_tasks_with_choice_languages_and_spelling_tiles(): void
    {
        $student = User::factory()->create();
        for ($index = 1; $index <= 12; $index++) {
            $this->addWord($student, "phrase {$index}", "русское выражение {$index}", audio: true);
        }

        $methods = ['ru_card', 'en_card', 'listening', 'spelling'];
        $this->actingAs($student)->patchJson('/api/study-settings', ['methods' => $methods, 'accent' => 'en-US'])->assertOk();
        $packet = $this->postJson('/api/study-sessions', ['word_limit' => 10])
            ->assertCreated()->assertJsonPath('mode', 'methods')->assertJsonPath('accent', 'en-US')->assertJsonCount(40, 'cards')->json();

        $cards = collect($packet['cards']);
        $this->assertSame(range(1, 40), $cards->pluck('id')->all());
        $this->assertSame($packet['cards'], StudySession::findOrFail($packet['id'])->cards);
        $this->assertCount(10, $cards->groupBy('word.id'));
        $wordOrder = $cards->take(10)->pluck('word.id')->all();
        foreach ($cards->chunk(10) as $round) {
            $this->assertSame($wordOrder, $round->pluck('word.id')->all());
        }
        foreach ($cards->groupBy('word.id') as $group) {
            $this->assertEqualsCanonicalizing($methods, $group->pluck('method')->all());
        }
        foreach ($cards as $index => $card) {
            if ($index > 0) {
                $this->assertNotSame($cards[$index - 1]['word']['id'], $card['word']['id']);
                $this->assertNotSame($cards[$index - 1]['method'], $card['method']);
            }
            $this->assertSame('learning', $card['kind']);
            $this->assertSame(match ($card['method']) {
                'ru_card', 'spelling' => $card['word']['russian'],
                'en_card' => $card['word']['english'],
                'listening' => '',
            }, $card['prompt']);

            if ($card['method'] === 'spelling') {
                $this->assertSame([], $card['options']);
                $tiles = array_column($card['spelling']['tiles'], 'id');
                sort($tiles);
                $this->assertSame($card['word']['english'], Spelling::assemble($card['spelling'], $tiles));
            } else {
                $this->assertCount(5, $card['options']);
                $correct = collect($card['options'])->sole('id', $card['word']['id']);
                $this->assertSame($card['word'][$card['method'] === 'ru_card' ? 'english' : 'russian'], $correct['text']);
            }
        }
    }

    public function test_review_methods_account_for_both_neighbors_before_the_preferred_direction(): void
    {
        $student = User::factory()->create();
        $this->addWord($student, 'letter', 'письмо', audio: true);
        $this->addWord($student, 'table', 'стол', audio: true);
        $firstReview = $this->addWord($student, 'house', 'дом');
        $lastReview = $this->addWord($student, 'water', 'вода');
        Word::create(['english' => 'light', 'russian' => 'свет']);
        foreach ([$firstReview, $lastReview] as $word) {
            $student->wordProgress()->where('word_id', $word->id)->sole()->forceFill([
                'learned_at' => now()->subWeek(),
                'next_review_at' => now()->subDay(),
                'answers' => ['ru_en' => ['incorrect' => 2]],
            ])->save();
        }

        $this->actingAs($student)->patchJson('/api/study-settings', [
            'methods' => ['ru_card', 'en_card', 'spelling', 'listening'],
            'accent' => 'en-GB',
        ])->assertOk();
        $cards = $this->postJson('/api/study-sessions', ['reviews' => ['min_gap' => 4, 'max_gap' => 4, 'horizon' => 60]])
            ->assertCreated()->assertJsonCount(10, 'cards')->json('cards');

        $this->assertSame(['ru_card', 'en_card', 'spelling'], array_column(array_slice($cards, 3, 3), 'method'));
        $this->assertSame('review', $cards[4]['kind']);
        $this->assertSame($firstReview->id, $cards[4]['word']['id']);
        $this->assertSame('review', $cards[9]['kind']);
        $this->assertSame($lastReview->id, $cards[9]['word']['id']);
        $this->assertSame('ru_card', $cards[9]['method']);
        foreach (array_slice($cards, 1) as $index => $next) {
            $this->assertNotSame($cards[$index]['word']['id'], $next['word']['id']);
            $this->assertNotSame($cards[$index]['method'], $next['method']);
        }
    }

    public function test_mixed_methods_skip_listening_for_words_without_recordings(): void
    {
        $this->seed(StarterWordSeeder::class);
        $student = User::factory()->create();
        $quiet = $this->addWord($student, 'quiet', 'тихий');
        $loud = $this->addWord($student, 'loud', 'громкий', audio: true);
        $this->actingAs($student)->patchJson('/api/study-settings', ['methods' => ['ru_card', 'listening'], 'accent' => 'en-GB'])->assertOk();

        $packet = $this->postJson('/api/study-sessions', [])->assertCreated()->assertJsonCount(3, 'cards')->json();
        $this->assertSame($packet['cards'], StudySession::findOrFail($packet['id'])->cards);
        $cards = collect($packet['cards']);
        $this->assertSame([$loud->id, $quiet->id, $loud->id], $cards->pluck('word.id')->all());
        $this->assertSame(['ru_card'], $cards->where('word.id', $quiet->id)->pluck('method')->all());
        $this->assertEqualsCanonicalizing(['ru_card', 'listening'], $cards->where('word.id', $loud->id)->pluck('method')->all());
        $this->postJson('/api/study-sessions', ['word_limit' => 1])->assertCreated()->assertJsonCount(1, 'cards')
            ->assertJsonPath('cards.0.word.id', $quiet->id)->assertJsonPath('cards.0.method', 'ru_card');
        $this->assertEquals(0, $student->wordProgress()->sum('shown_count'));
    }

    public function test_listening_only_uses_words_with_recordings_before_applying_the_limit(): void
    {
        $this->seed(StarterWordSeeder::class);
        $student = User::factory()->create();
        $this->addWord($student, 'quiet', 'тихий');
        $this->actingAs($student)->patchJson('/api/study-settings', ['methods' => ['listening'], 'accent' => 'en-US'])->assertOk();
        $this->postJson('/api/study-sessions', [])->assertUnprocessable()->assertJsonValidationErrors(['words']);
        $this->assertDatabaseCount('study_sessions', 0);

        $loud = $this->addWord($student, 'loud', 'громкий', audio: true);
        $bright = $this->addWord($student, 'bright', 'яркий', audio: true);
        $this->postJson('/api/study-sessions', ['word_limit' => 1])->assertCreated()->assertJsonCount(1, 'cards')
            ->assertJsonPath('cards.0.word.id', $loud->id)->assertJsonPath('cards.0.method', 'listening');
        $cards = $this->postJson('/api/study-sessions', [])->assertCreated()->assertJsonCount(2, 'cards')->json('cards');
        $this->assertEqualsCanonicalizing([$loud->id, $bright->id], array_column(array_column($cards, 'word'), 'id'));
    }

    public function test_spelling_preserves_separators_and_counts_the_first_error_after_a_verified_correction(): void
    {
        $student = User::factory()->create();
        $letter = $this->addWord($student, 'letter', 'письмо');
        $this->addWord($student, 'a lot', 'много');
        $this->addWord($student, "don't re-enter", 'не входи снова');
        $this->actingAs($student)->patchJson('/api/study-settings', ['methods' => ['spelling'], 'accent' => 'en-GB'])->assertOk();
        $packet = $this->postJson('/api/study-sessions', [])->assertCreated()->assertJsonCount(3, 'cards')->json();
        $at = now();
        $history = [];
        foreach ($packet['cards'] as $card) {
            $tiles = array_column($card['spelling']['tiles'], 'id');
            $this->assertNotSame($card['word']['english'], Spelling::assemble($card['spelling'], $tiles));
            sort($tiles);
            $this->assertSame($card['word']['english'], Spelling::assemble($card['spelling'], $tiles));
            $answer = $tiles;
            $presentation = ['card_id' => $card['id'], 'shown_at' => $at->toISOString()];
            if ($card['word']['id'] === $letter->id) {
                [$answer[0], $answer[1]] = [$answer[1], $answer[0]];
                $presentation['confirmed_at'] = $at->copy()->addSeconds(2)->toISOString();
                $presentation['corrected_tiles'] = $tiles;
            }
            $presentation['answer'] = ['tile_ids' => $answer, 'at' => $at->copy()->addSecond()->toISOString()];
            $history[] = $presentation;
        }
        $byWord = collect($packet['cards'])->keyBy('word.english');
        $this->assertSame([null, ' ', null, null, null], $byWord['a lot']['spelling']['slots']);
        $this->assertEqualsCanonicalizing(["'", ' ', '-'], array_values(array_filter($byWord["don't re-enter"]['spelling']['slots'])));
        $this->assertEqualsCanonicalizing(['l', 'e', 't', 't', 'e', 'r'], array_column($byWord['letter']['spelling']['tiles'], 'text'));

        $url = "/api/study-sessions/{$packet['id']}/completion";
        $firstIncorrect = collect($history)->search(fn ($item) => isset($item['corrected_tiles']));
        $broken = $history;
        $broken[$firstIncorrect]['corrected_tiles'] = $broken[$firstIncorrect]['answer']['tile_ids'];
        $this->postJson($url, ['reason' => 'completed', 'presentations' => $broken])
            ->assertUnprocessable()->assertJsonValidationErrors(["presentations.{$firstIncorrect}.corrected_tiles"]);
        $broken[$firstIncorrect]['answer']['tile_ids'] = array_fill(0, 6, 1);
        $this->postJson($url, ['reason' => 'completed', 'presentations' => $broken])
            ->assertUnprocessable()->assertJsonValidationErrors(["presentations.{$firstIncorrect}.answer.tile_ids"]);
        $this->assertEquals(0, $student->wordProgress()->sum('shown_count'));

        $result = ['reason' => 'completed', 'presentations' => $history];
        $summary = $this->postJson($url, $result)->assertOk()->assertJsonPath('correct', 2)->assertJsonPath('incorrect', 1)->json();
        $this->postJson($url, $result)->assertOk()->assertExactJson($summary);
        $this->assertSame(['ru_en' => ['incorrect' => 1]], $student->wordProgress()->where('word_id', $letter->id)->sole()->answers);
    }

    public function test_learned_status_skips_all_remaining_methods_for_the_same_word(): void
    {
        $student = User::factory()->create();
        $word = $this->addWord($student, 'letter', 'письмо', audio: true);
        for ($index = 1; $index <= 4; $index++) {
            Word::create(['english' => "word {$index}", 'russian' => "слово {$index}"]);
        }
        $methods = ['ru_card', 'en_card', 'listening', 'spelling'];
        $this->actingAs($student)->patchJson('/api/study-settings', [
            'methods' => $methods,
            'accent' => 'en-GB',
        ])->assertOk();
        $packet = $this->postJson('/api/study-sessions', [])->assertCreated()->assertJsonCount(4, 'cards')->json();
        $this->assertSame(array_fill(0, 4, $word->id), array_column(array_column($packet['cards'], 'word'), 'id'));
        $this->assertSame($methods, array_column($packet['cards'], 'method'));
        $at = now()->toISOString();
        $learned = ['card_id' => 1, 'shown_at' => $at, 'action' => ['type' => 'learned', 'at' => $at]];
        $url = "/api/study-sessions/{$packet['id']}/completion";
        $this->postJson($url, ['reason' => 'completed', 'presentations' => [$learned, ['card_id' => 2, 'shown_at' => $at]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['presentations.1.card_id']);
        $this->postJson($url, ['reason' => 'completed', 'presentations' => [$learned]])->assertOk()
            ->assertJsonPath('shown', 1)->assertJsonPath('learned', 1);
        $this->assertSame(1, $student->wordProgress()->sole()->shown_count);
    }

    public function test_legacy_packet_and_saved_result_hash_remain_valid(): void
    {
        $student = User::factory()->create();
        $word = $this->addWord($student, 'letter', 'письмо');
        $session = $student->studySessions()->create(['mode' => 'ru', 'cards' => [[
            'id' => 1,
            'kind' => 'learning',
            'direction' => 'ru_en',
            'word' => $word->only(['id', 'english', 'russian']),
            'prompt' => $word->russian,
            'options' => [['id' => $word->id, 'text' => $word->english]],
            'answer_id' => $word->id,
        ]]]);
        $at = now()->toISOString();
        $answer = ['option_id' => $word->id, 'at' => $at];
        $body = ['reason' => 'completed', 'presentations' => [['card_id' => 1, 'shown_at' => $at, 'answer' => $answer]]];
        $legacyHistory = ['reason' => 'completed', 'presentations' => [[
            'card_id' => 1,
            'shown_at' => $at,
            'revealed_at' => null,
            'answer' => $answer,
            'confirmed_at' => null,
            'action' => null,
        ]]];
        $url = "/api/study-sessions/{$session->id}/completion";

        $summary = $this->actingAs($student)->postJson($url, $body)->assertOk()->assertJsonPath('correct', 1)->json();
        $this->assertSame(hash('sha256', json_encode($legacyHistory, JSON_THROW_ON_ERROR)), $session->fresh()->result_hash);
        $this->postJson($url, $body)->assertOk()->assertExactJson($summary);
        $this->assertSame(1, $student->wordProgress()->sole()->shown_count);
    }

    private function addWord(User $student, string $english, string $russian, bool $audio = false): Word
    {
        $word = Word::create([
            'english' => $english,
            'russian' => $russian,
            'level' => 'A0',
            'audio' => $audio ? ['en-GB' => ['url' => 'https://example.test/word.mp3']] : null,
        ]);
        $student->wordProgress()->create(['word_id' => $word->id]);

        return $word;
    }
}
