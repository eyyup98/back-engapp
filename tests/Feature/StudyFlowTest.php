<?php

namespace Tests\Feature;

use App\Models\StudySession;
use App\Models\User;
use App\Models\Word;
use Carbon\CarbonImmutable;
use Database\Seeders\StarterWordSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudyFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-04 10:00:00', 'UTC'));
        $this->seed(StarterWordSeeder::class);
    }

    public function test_twenty_words_minus_five_learned_plus_ten_new_gives_twenty_five_active(): void
    {
        $this->seed(StarterWordSeeder::class);
        $this->assertDatabaseCount('words', 20);
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->postJson('/api/study-words', ['count' => 20, 'level' => 'A0'])
            ->assertOk()->assertJsonPath('active_count', 20)->assertJsonCount(20, 'added_word_ids');
        $session = $this->postJson('/api/study-sessions', ['mode' => 'en'])
            ->assertCreated()->assertJsonCount(20, 'cards')->json();

        $presentations = [];
        foreach ($session['cards'] as $index => $card) {
            $this->assertCount(5, $card['options']);
            $this->assertCount(5, array_unique(array_column($card['options'], 'text')));
            $this->assertContains($card['answer_id'], array_column($card['options'], 'id'));
            $this->assertSame('en_ru', $card['direction']);
            $at = now()->addSeconds($index)->toISOString();
            $presentation = [
                'card_id' => $card['id'],
                'shown_at' => $at,
                'answer' => ['option_id' => $card['answer_id'], 'at' => $at],
            ];
            if ($index < 5) {
                $presentation['action'] = ['type' => 'learned', 'at' => $at];
            }
            $presentations[] = $presentation;
        }

        $this->travel(1)->minute();
        $finish = ['reason' => 'completed', 'presentations' => $presentations];
        $url = "/api/study-sessions/{$session['id']}/completion";
        $summary = $this->postJson($url, $finish)
            ->assertOk()->assertJsonPath('correct', 20)->assertJsonPath('learned', 5)->json();
        $this->postJson($url, $finish)->assertOk()->assertExactJson($summary);
        $this->postJson($url, ['reason' => 'early', 'presentations' => []])->assertConflict();
        $this->assertEquals(20, $user->wordProgress()->sum('shown_count'));

        for ($index = 1; $index <= 10; $index++) {
            Word::create([
                'english' => "fixture {$index}",
                'russian' => "тестовое слово {$index}",
                'ipa' => '/ˈfɪkstʃə/',
                'level' => 'A0',
                'frequency_rank' => 10000 + $index,
                'part_of_speech' => 'noun',
            ]);
        }

        $this->postJson('/api/study-words', ['count' => 10, 'level' => 'A0'])
            ->assertOk()->assertJsonCount(10, 'added_word_ids')
            ->assertJsonPath('active_count', 25)->assertJsonPath('learned_count', 5);

        $cards = $this->postJson('/api/study-sessions', ['mode' => 'mixed'])
            ->assertCreated()->assertJsonCount(50, 'cards')->json('cards');
        $learnedIds = $user->wordProgress()->whereNotNull('learned_at')->pluck('word_id')->all();
        foreach (collect($cards)->groupBy('word.id') as $wordId => $pair) {
            $this->assertNotContains($wordId, $learnedIds);
            $this->assertEqualsCanonicalizing(['en_ru', 'ru_en'], $pair->pluck('direction')->all());
        }
    }

    public function test_a_review_error_preserves_learned_status_and_relearning_preserves_the_history(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->postJson('/api/study-words', ['count' => 20])->assertOk();
        $due = $user->wordProgress()->firstOrFail();
        $due->forceFill([
            'shown_count' => 4,
            'learned_at' => now()->subDays(3),
            'status_changed_at' => now()->subDays(3),
            'next_review_at' => now(),
        ])->save();
        $later = $user->wordProgress()->whereKeyNot($due->id)->firstOrFail();
        $later->forceFill(['learned_at' => now(), 'next_review_at' => now()->addDays(30)])->save();

        $session = $this->postJson('/api/study-sessions', ['mode' => 'ru'])
            ->assertCreated()->assertJsonCount(19, 'cards')->json();
        $cards = collect($session['cards']);
        $review = $cards->sole('kind', 'review');
        $hinted = $cards->firstWhere('kind', 'learning');
        $wrong = collect($review['options'])->firstWhere('id', '!=', $review['answer_id']);
        $this->assertSame($due->word_id, $review['word']['id']);
        $this->assertFalse($cards->contains('word.id', $later->word_id));
        $shownAt = now()->toImmutable();

        $this->travel(2)->days();
        $this->postJson("/api/study-sessions/{$session['id']}/completion", [
            'reason' => 'early',
            'presentations' => [
                [
                    'card_id' => $hinted['id'],
                    'shown_at' => $shownAt->toISOString(),
                    'revealed_at' => $shownAt->addSecond()->toISOString(),
                    'answer' => ['option_id' => $hinted['answer_id'], 'at' => $shownAt->addSeconds(2)->toISOString()],
                ],
                [
                    'card_id' => $review['id'],
                    'shown_at' => $shownAt->toISOString(),
                    'answer' => ['option_id' => $wrong['id'], 'at' => $shownAt->addSeconds(3)->toISOString()],
                    'confirmed_at' => $shownAt->addSeconds(4)->toISOString(),
                ],
            ],
        ])->assertOk()->assertJsonPath('correct', 0)->assertJsonPath('hinted', 1)->assertJsonPath('incorrect', 1);

        $due->refresh();
        $this->assertSame(5, $due->shown_count);
        $this->assertNotNull($due->learned_at);
        $this->assertTrue($due->last_shown_at->equalTo($shownAt));
        $this->assertTrue($due->next_review_at->equalTo($shownAt->addDays(7)->addSeconds(4)));

        $this->travel(6)->days();
        $session = $this->postJson('/api/study-sessions', ['mode' => 'ru'])->assertCreated()->json();
        $review = collect($session['cards'])->sole('kind', 'review');
        $this->postJson("/api/study-sessions/{$session['id']}/completion", [
            'reason' => 'early',
            'presentations' => [[
                'card_id' => $review['id'],
                'shown_at' => now()->toISOString(),
                'action' => ['type' => 'relearn', 'at' => now()->toISOString()],
            ]],
        ])->assertOk()->assertJsonPath('relearning', 1);

        $due->refresh();
        $this->assertNull($due->learned_at);
        $this->assertNull($due->next_review_at);
        $this->assertSame(6, $due->shown_count);
        $this->assertSame(['ru_en' => ['incorrect' => 1]], $due->answers);
        $this->assertNotNull(StudySession::findOrFail($session['id'])->history);
    }

    public function test_invalid_results_are_rolled_back_and_another_account_cannot_submit_them(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAs($owner);
        $this->postJson('/api/study-words', ['count' => 2])->assertOk();
        $session = $this->postJson('/api/study-sessions', ['mode' => 'en'])->assertCreated()->json();
        $url = "/api/study-sessions/{$session['id']}/completion";
        $this->actingAs($other)->postJson($url, ['reason' => 'early', 'presentations' => []])->assertNotFound();

        $this->actingAs($owner)->postJson($url, [
            'reason' => 'completed',
            'presentations' => [
                ['card_id' => 1, 'shown_at' => now()->toISOString()],
                [
                    'card_id' => 2,
                    'shown_at' => now()->toISOString(),
                    'answer' => ['option_id' => 99999, 'at' => now()->toISOString()],
                ],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['presentations.1.answer.option_id']);

        $this->assertEquals(0, $owner->wordProgress()->sum('shown_count'));
        $this->assertNull(StudySession::findOrFail($session['id'])->completed_at);
    }

    public function test_random_additions_use_the_frequent_window_and_manual_additions_are_repeatable(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $firstFifteen = Word::query()->orderBy('frequency_rank')->limit(15)->pluck('id')->all();
        $added = $this->postJson('/api/study-words', ['count' => 5, 'level' => 'A0'])
            ->assertOk()->assertJsonCount(5, 'added_word_ids')->json('added_word_ids');
        $this->assertEmpty(array_diff($added, $firstFifteen));
        $this->postJson('/api/study-words', ['word_ids' => $added])
            ->assertOk()->assertJsonPath('active_count', 5)->assertJsonCount(0, 'added_word_ids');
        $this->getJson('/api/study-words')->assertOk()->assertJsonCount(5, 'data');
        $this->getJson('/api/words?level=A0')->assertOk()->assertJsonCount(20, 'data');
    }
}
