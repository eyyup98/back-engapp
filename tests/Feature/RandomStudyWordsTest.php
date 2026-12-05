<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Word;
use Database\Seeders\StarterWordSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RandomStudyWordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_draws_from_shared_and_own_visible_new_words(): void
    {
        $this->seed(StarterWordSeeder::class);
        [$user, $other] = User::factory()->count(2)->create();
        $own = $user->personalWords()->create(['english' => 'my word', 'russian' => 'моё слово']);
        $learning = $user->personalWords()->create(['english' => 'study', 'russian' => 'изучать']);
        $learned = $user->personalWords()->create(['english' => 'remember', 'russian' => 'помнить']);
        $user->personalWords()->create(['english' => 'removed', 'russian' => 'удалённый'])->delete();
        $other->personalWords()->create(['english' => 'private', 'russian' => 'личный']);
        $user->wordProgress()->create(['word_id' => $learning->id]);
        $user->wordProgress()->create(['word_id' => $learned->id])->forceFill(['learned_at' => now()])->save();

        $added = $this->actingAs($user)->postJson('/api/study-words', ['count' => 100, 'section' => 'all'])
            ->assertOk()->assertJsonPath('active_count', 22)->assertJsonPath('learned_count', 1)->json('added_word_ids');

        $this->assertEqualsCanonicalizing([...Word::shared()->pluck('id')->all(), $own->id], $added);
        $this->assertSame(0, $other->wordProgress()->count());
    }

    public function test_level_and_mine_limit_candidates_and_an_empty_selection_keeps_the_study_pool(): void
    {
        $this->seed(StarterWordSeeder::class);
        [$user, $other] = User::factory()->count(2)->create();
        $level = Word::create(['english' => 'test level selection', 'russian' => 'выбор уровня', 'level' => 'A1']);
        $own = $user->personalWords()->create(['english' => 'own card', 'russian' => 'своя карточка', 'level' => 'A1']);
        $foreign = $other->personalWords()->create(['english' => 'foreign card', 'russian' => 'чужая карточка']);
        $current = Word::shared()->where('level', 'A0')->firstOrFail();
        $user->wordProgress()->create(['word_id' => $current->id]);

        $this->actingAs($user)->postJson('/api/study-words', ['count' => 5, 'section' => 'A1'])
            ->assertOk()->assertJsonPath('added_word_ids', [$level->id])->assertJsonPath('active_count', 2);
        $this->postJson('/api/study-words', ['count' => 5, 'section' => 'mine'])
            ->assertOk()->assertJsonPath('added_word_ids', [$own->id])->assertJsonPath('active_count', 3);
        $this->postJson('/api/study-words', ['count' => 5, 'section' => 'mine'])
            ->assertOk()->assertJsonPath('added_word_ids', [])->assertJsonPath('active_count', 3);
        $this->postJson('/api/study-sessions', ['mode' => 'en', 'word_limit' => 1])
            ->assertCreated()->assertJsonCount(1, 'cards')->assertJsonPath('cards.0.word.id', $current->id);
        $this->actingAs($other)->postJson('/api/study-words', ['count' => 5, 'section' => 'mine'])
            ->assertOk()->assertJsonPath('added_word_ids', [$foreign->id]);
    }

    public function test_random_request_retries_keep_the_same_selection_including_empty_results(): void
    {
        $user = User::factory()->create();
        foreach (['first', 'second'] as $label) {
            $user->personalWords()->create(['english' => $label, 'russian' => 'карточка']);
        }
        $this->actingAs($user);

        $request = ['count' => 1, 'section' => 'mine', 'request_id' => (string) Str::uuid()];
        $response = $this->postJson('/api/study-words', $request)->assertOk()->assertJsonCount(1, 'added_word_ids');
        $this->postJson('/api/study-words', $request)->assertOk()->assertExactJson($response->json());
        $this->postJson('/api/study-words', array_replace($request, ['count' => 2]))->assertConflict();
        $this->assertSame(1, $user->wordProgress()->count());

        $empty = ['count' => 1, 'section' => 'A0', 'request_id' => (string) Str::uuid()];
        $this->postJson('/api/study-words', $empty)->assertOk()->assertJsonPath('added_word_ids', []);
        Word::create(['english' => 'now available', 'russian' => 'теперь доступно', 'level' => 'A0']);
        $this->postJson('/api/study-words', $empty)->assertOk()->assertJsonPath('added_word_ids', []);
        $this->assertSame(1, $user->wordProgress()->count());
    }
}
