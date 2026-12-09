<?php

namespace Tests\Feature;

use App\Models\StudySession;
use App\Models\User;
use App\Models\Word;
use Database\Seeders\StarterWordSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PersonalWordTest extends TestCase
{
    use RefreshDatabase;

    public function test_creation_saves_a_new_card_without_progress_and_reuses_existing_pairs(): void
    {
        $this->seed(StarterWordSeeder::class);
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $pair = ['english' => 'take it easy', 'russian' => 'не напрягайся'];
        $this->postJson('/api/personal-words', $pair)->assertUnauthorized();

        $created = $this->actingAs($owner)->postJson('/api/personal-words', $pair + ['owner_id' => $other->id])
            ->assertOk()->assertJsonPath('word.english', 'take it easy')->assertJsonPath('word.russian', 'не напрягайся')
            ->assertJsonPath('word.is_personal', true)->assertJsonPath('word.is_added', false)->assertJsonPath('word.status', 'new')
            ->assertJsonPath('word.ipa', null)->assertJsonPath('word.level', null)->assertJsonPath('word.frequency_rank', null)
            ->assertJsonPath('word.part_of_speech', null)->assertJsonPath('word.audio', null)
            ->assertJsonMissingPath('word.owner_id')->assertJsonMissingPath('word.owner_scope')
            ->assertJsonPath('new_count', 21)->assertJsonPath('active_count', 0)->assertJsonPath('learned_count', 0);
        $id = $created->json('word.id');
        $this->assertDatabaseHas('words', ['id' => $id, 'owner_id' => $owner->id]);
        $this->postJson('/api/personal-words', $pair)->assertOk()->assertExactJson($created->json());
        $this->assertSame(0, $owner->wordProgress()->count());
        $this->getJson('/api/words?source=mine&status=new')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $id);

        $this->postJson('/api/study-words', ['word_ids' => [$id]])->assertOk()->assertJsonPath('added_word_ids', [$id])
            ->assertJsonPath('new_count', 20)->assertJsonPath('active_count', 1)->assertJsonPath('learned_count', 0);
        $this->getJson('/api/words?source=mine&status=new')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/words?source=mine&status=learning')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $id);
        $this->postJson('/api/personal-words', $pair)->assertOk()
            ->assertJsonPath('word.id', $id)->assertJsonPath('word.status', 'learning');

        $progress = $owner->wordProgress()->sole();
        $progress->forceFill(['learned_at' => now(), 'shown_count' => 3])->save();
        $this->postJson('/api/personal-words', $pair + ['ipa' => '/ignored/'])->assertOk()
            ->assertJsonPath('word.id', $id)->assertJsonPath('word.ipa', null)->assertJsonPath('word.status', 'learned')
            ->assertJsonPath('active_count', 0)->assertJsonPath('learned_count', 1);
        $this->assertEquals($progress->getRawOriginal(), $progress->fresh()->getRawOriginal());

        $house = Word::shared()->where('english', 'house')->sole();
        $this->postJson('/api/personal-words', $house->only(['english', 'russian']))->assertOk()
            ->assertJsonPath('word.id', $house->id)->assertJsonPath('word.is_personal', false)->assertJsonPath('word.status', 'new')
            ->assertJsonPath('new_count', 20)->assertJsonPath('active_count', 0)->assertJsonPath('learned_count', 1);
        $this->postJson('/api/personal-words', ['english' => 'house', 'russian' => 'жилой дом', 'ipa' => '/haʊs/'])
            ->assertOk()->assertJsonPath('word.is_personal', true)->assertJsonPath('word.ipa', '/haʊs/');
        $this->assertSame(2, $owner->personalWords()->count());
        $this->assertSame(20, Word::shared()->count());

        $otherId = $this->actingAs($other)->postJson('/api/personal-words', $pair)->assertOk()
            ->assertJsonPath('new_count', 21)->assertJsonPath('active_count', 0)->assertJsonPath('learned_count', 0)->json('word.id');
        $this->assertNotSame($id, $otherId);
    }

    public function test_mine_combines_with_search_status_level_and_pagination(): void
    {
        $this->seed(StarterWordSeeder::class);
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $ids = [];
        for ($index = 1; $index <= 31; $index++) {
            $word = $owner->personalWords()->create(['english' => "easy phrase {$index}", 'russian' => "фраза {$index}"]);
            $owner->wordProgress()->create(['word_id' => $word->id]);
            $ids[] = $word->id;
        }

        $this->actingAs($other)->postJson('/api/personal-words', ['english' => 'easy, now!', 'russian' => 'спокойно!'])
            ->assertOk();
        $owner->personalWords()->create(['english' => 'easy just added to the dictionary', 'russian' => 'новая карточка']);
        $this->actingAs($owner)->postJson('/api/personal-words', ['english' => 'gently!', 'russian' => 'полегче!'])->assertOk();

        $response = $this->getJson('/api/words?source=mine&search=easy&status=learning&page=2')
            ->assertOk()->assertJsonPath('total', 31)->assertJsonPath('current_page', 2)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ids[30])->assertJsonPath('data.0.is_personal', true);
        parse_str(parse_url($response->json('prev_page_url'), PHP_URL_QUERY), $query);
        $this->assertEquals(['source' => 'mine', 'search' => 'easy', 'status' => 'learning', 'page' => '1'], $query);

        $this->getJson('/api/words?source=mine&search=easy&status=learning&level=A0')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/words?level=A0')->assertOk()->assertJsonPath('total', 20)->assertJsonPath('data.0.is_personal', false);
        $this->getJson('/api/words?source=unknown')->assertUnprocessable()->assertJsonValidationErrors(['source']);
    }

    public function test_access_scope_covers_catalog_progress_explicit_adds_and_mixed_packets(): void
    {
        $this->seed(StarterWordSeeder::class);
        [$first, $second] = User::factory()->count(2)->create();
        $firstId = $this->actingAs($first)->postJson('/api/personal-words', ['english' => 'take it easy', 'russian' => 'не напрягайся'])
            ->assertOk()->json('word.id');
        $secondId = $this->actingAs($second)->postJson('/api/personal-words', ['english' => 'keep it up', 'russian' => 'так держать'])
            ->assertOk()->json('word.id');

        foreach ([[$first, $firstId, $secondId], [$second, $secondId, $firstId]] as [$user, $own, $foreign]) {
            $this->actingAs($user)->getJson('/api/words')->assertOk()->assertJsonPath('total', 21)
                ->assertJsonPath('data.20.id', $own);
            $this->postJson('/api/study-words', ['word_ids' => [$own]])->assertOk()
                ->assertJsonPath('active_count', 1)->assertJsonPath('added_word_ids', [$own]);
            $this->postJson('/api/study-words', ['word_ids' => [$foreign]])->assertUnprocessable()
                ->assertJsonValidationErrors(['word_ids.0']);

            // Even a stale progress entry must not grant access to someone else's card.
            $user->wordProgress()->create(['word_id' => $foreign]);
            $this->postJson("/api/study-words/{$foreign}/relearn")->assertNotFound();
            $this->getJson('/api/study-words')->assertOk()->assertJsonPath('active_count', 1)
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.word_id', $own);

            $cards = collect($this->postJson('/api/study-sessions', ['mode' => 'mixed', 'word_limit' => 1])
                ->assertCreated()->assertJsonCount(2, 'cards')->json('cards'));
            $this->assertSame([$own, $own], $cards->pluck('word.id')->all());
            $this->assertEqualsCanonicalizing(['en_ru', 'ru_en'], $cards->pluck('direction')->all());
            foreach ($cards as $card) {
                $this->assertCount(5, $card['options']);
                $this->assertNotContains($foreign, array_column($card['options'], 'id'));
                $this->assertContains($own, array_column($card['options'], 'id'));
            }
        }
    }

    public function test_random_additions_and_level_counts_use_shared_words_but_totals_include_visible_personal_words(): void
    {
        $this->seed(StarterWordSeeder::class);
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $candidate = $owner->personalWords()->create(['english' => 'private addition', 'russian' => 'личная запись', 'level' => 'A0']);
        $learning = $owner->personalWords()->create(['english' => 'private learning', 'russian' => 'личное в изучении']);
        $learned = $owner->personalWords()->create(['english' => 'private learned', 'russian' => 'личное выученное', 'level' => 'A0']);
        $removed = $owner->personalWords()->create(['english' => 'private removed', 'russian' => 'личное удалённое', 'level' => 'A0']);
        $other->personalWords()->create(['english' => 'foreign addition', 'russian' => 'чужая запись', 'level' => 'A0']);
        $owner->wordProgress()->create(['word_id' => $learning->id]);
        $owner->wordProgress()->create(['word_id' => $learned->id])->forceFill(['learned_at' => now()])->save();
        $removed->delete();

        $added = $this->actingAs($owner)->postJson('/api/study-words', ['count' => 22])->assertOk()
            ->assertJsonPath('new_count', 1)->assertJsonPath('active_count', 21)->assertJsonPath('learned_count', 1)
            ->assertJsonCount(20, 'added_word_ids');
        $this->assertNotContains($candidate->id, $added->json('added_word_ids'));
        $this->getJson('/api/study-words')->assertOk()
            ->assertJsonPath('new_count', 1)->assertJsonPath('active_count', 21)->assertJsonPath('learned_count', 1)
            ->assertJsonPath('level_counts.0', [
                'level' => 'A0', 'total_count' => 20, 'new_count' => 0, 'active_count' => 20, 'learned_count' => 0,
            ])
            ->assertJsonPath('personal_counts', [
                'total_count' => 3, 'new_count' => 1, 'active_count' => 1, 'learned_count' => 1,
            ]);
        $this->actingAs($other)->getJson('/api/study-words')->assertOk()
            ->assertJsonPath('personal_counts', [
                'total_count' => 1, 'new_count' => 1, 'active_count' => 0, 'learned_count' => 0,
            ]);
    }

    public function test_only_the_owner_can_edit_or_delete_and_validation_preserves_existing_progress(): void
    {
        $this->seed(StarterWordSeeder::class);
        [$owner, $other] = User::factory()->count(2)->create();
        $phrase = ['english' => "Don't rush, please.", 'russian' => 'Не торопись, пожалуйста.'];
        $foreign = $other->personalWords()->create($phrase);
        $word = $owner->personalWords()->create(['english' => 'slow down', 'russian' => 'помедленнее']);
        $retired = $owner->personalWords()->create(['english' => 'steady', 'russian' => 'спокойный']);
        $retired->delete();
        $progress = $owner->wordProgress()->create(['word_id' => $word->id]);
        $progress->forceFill([
            'shown_count' => 5, 'answers' => ['en_ru' => ['correct' => 4]], 'last_shown_at' => now()->subDays(3),
            'learned_at' => now()->subDays(3), 'status_changed_at' => now()->subDays(3), 'next_review_at' => now(), 'review_step' => 2,
        ])->save();
        $before = $progress->fresh()->getRawOriginal();
        $shared = Word::shared()->where('english', 'house')->sole();
        $url = "/api/personal-words/{$word->id}";
        $this->patchJson($url, $phrase)->assertUnauthorized();
        $this->deleteJson($url)->assertUnauthorized();
        $this->actingAs($owner);
        foreach ([$foreign->id, $shared->id, 99999] as $unavailable) {
            $this->patchJson("/api/personal-words/{$unavailable}", ['english' => ''])->assertNotFound();
            $this->deleteJson("/api/personal-words/{$unavailable}")->assertNotFound();
        }

        $this->postJson('/api/personal-words', ['english' => " \t ", 'russian' => str_repeat('я', 256), 'ipa' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors(['english', 'russian', 'ipa']);
        $this->patchJson($url, ['english' => null, 'russian' => str_repeat('я', 256), 'ipa' => str_repeat('ə', 256)])
            ->assertUnprocessable()->assertJsonValidationErrors(['english', 'russian', 'ipa']);

        foreach ([$shared, $retired] as $collision) {
            $this->patchJson($url, $collision->only(['english', 'russian']))->assertUnprocessable()->assertJsonValidationErrors(['english']);
        }

        $this->patchJson($url, $phrase + ['ipa' => '/dəʊnt rʌʃ/'])->assertOk()
            ->assertJsonPath('word.id', $word->id)->assertJsonPath('word.english', $phrase['english'])
            ->assertJsonPath('word.status', 'learned')->assertJsonPath('learned_count', 1);
        $this->patchJson($url, ['ipa' => null])->assertOk()
            ->assertJsonPath('word.english', $phrase['english'])->assertJsonPath('word.ipa', null);
        $this->assertEquals($before, $progress->fresh()->getRawOriginal());
        $this->assertSame($phrase['english'], $foreign->fresh()->english);
    }

    public function test_edit_delete_and_restore_keep_old_packets_and_progress_valid(): void
    {
        $this->seed(StarterWordSeeder::class);
        $owner = User::factory()->create();
        $id = $this->actingAs($owner)->postJson('/api/personal-words', ['english' => 'take it easy', 'russian' => 'не напрягайся'])
            ->assertOk()->json('word.id');
        $shared = Word::shared()->where('english', 'house')->sole();
        $this->postJson('/api/study-words', ['word_ids' => [$id, $shared->id]])->assertOk();
        $packet = $this->postJson('/api/study-sessions', ['mode' => 'mixed'])->assertCreated()->assertJsonCount(4, 'cards')->json();
        $oldCard = collect($packet['cards'])->firstWhere('word.id', $id);
        $at = now()->toISOString();
        $finish = ['reason' => 'early', 'presentations' => [[
            'card_id' => $oldCard['id'], 'shown_at' => $at,
            'answer' => ['option_id' => $oldCard['answer_id'], 'at' => $at], 'action' => ['type' => 'learned', 'at' => $at],
        ]]];

        $url = "/api/personal-words/{$id}";
        $this->patchJson($url, ['russian' => 'расслабься'])->assertOk()->assertJsonPath('word.id', $id);
        $edited = $this->postJson('/api/study-sessions', ['mode' => 'mixed'])->assertCreated()->json('cards');
        $this->assertSame('расслабься', collect($edited)->firstWhere('word.id', $id)['word']['russian']);
        $this->assertEquals($packet['cards'], StudySession::findOrFail($packet['id'])->cards);
        $this->assertSame('не напрягайся', $oldCard['word']['russian']);

        $deleted = $this->deleteJson($url)->assertOk()->assertExactJson([
            'word_id' => $id, 'new_count' => 19, 'active_count' => 1, 'learned_count' => 0,
        ]);
        $deletedAt = Word::withTrashed()->findOrFail($id)->deleted_at;
        $this->travel(2)->seconds();
        $this->deleteJson($url)->assertOk()->assertExactJson($deleted->json());
        $this->assertTrue($deletedAt->equalTo(Word::withTrashed()->findOrFail($id)->deleted_at));
        $this->getJson('/api/words?source=mine')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/study-words')->assertOk()->assertJsonPath('active_count', 1)->assertJsonCount(1, 'data');
        $this->postJson('/api/study-words', ['word_ids' => [$id]])->assertUnprocessable()->assertJsonValidationErrors(['word_ids.0']);
        $this->postJson("/api/study-words/{$id}/relearn")->assertNotFound();
        $newCards = $this->postJson('/api/study-sessions', ['mode' => 'mixed'])->assertCreated()->assertJsonCount(2, 'cards')->json('cards');
        foreach ($newCards as $card) {
            $this->assertSame($shared->id, $card['word']['id']);
            $this->assertNotContains($id, array_column($card['options'], 'id'));
        }

        $completionUrl = "/api/study-sessions/{$packet['id']}/completion";
        $summary = $this->postJson($completionUrl, $finish)->assertOk()
            ->assertJsonPath('correct', 1)->assertJsonPath('learned', 1)->json();
        $this->postJson($completionUrl, $finish)->assertOk()->assertExactJson($summary);
        $this->getJson('/api/study-words')->assertOk()->assertJsonPath('learned_count', 0);
        $progress = $owner->wordProgress()->where('word_id', $id)->sole();
        $this->assertSame(1, $progress->shown_count);
        $this->assertNotNull($progress->next_review_at);

        Word::create([
            'english' => 'take it easy', 'russian' => 'расслабься', 'ipa' => '/teɪk ɪt ˈiːzi/',
            'level' => 'A2', 'frequency_rank' => 99999, 'part_of_speech' => 'phrase',
        ]);
        $this->postJson('/api/personal-words', ['english' => 'take it easy', 'russian' => 'расслабься'])->assertOk()
            ->assertJsonPath('word.id', $id)->assertJsonPath('word.status', 'learned')
            ->assertJsonPath('active_count', 1)->assertJsonPath('learned_count', 1);
        $this->assertNull(Word::findOrFail($id)->deleted_at);
        $this->assertEquals($progress->getRawOriginal(), $progress->fresh()->getRawOriginal());
    }
}
