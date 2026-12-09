<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Word;
use Carbon\CarbonImmutable;
use Database\Seeders\StarterWordSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudyWordLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_limited_session_uses_progress_before_shuffling_and_after_saving(): void
    {
        $time = CarbonImmutable::parse('2026-12-04T10:00:00Z');
        $this->travelTo($time);
        $user = User::factory()->create();
        $this->actingAs($user);
        $words = collect(range(0, 99))->map(fn (int $index): Word => $this->word($index));
        $priorities = [];
        foreach ($words->reverse() as $index => $word) {
            [$shownCount, $lastShownAt] = match (true) {
                $index < 10 => [1, $time->subDay()],
                $index < 20 || $index >= 94 => [1, $time->subDays(3)],
                $index < 70 => [2, $time->subDays(30)],
                $index < 90 => [0, null],
                default => [1, $time->subDays(7)],
            };
            $user->wordProgress()->create(['word_id' => $word->id])->forceFill([
                'shown_count' => $shownCount,
                'last_shown_at' => $lastShownAt,
            ])->save();
            $priorities[$word->id] = [$shownCount, $lastShownAt?->getTimestamp() ?? 0, $word->id];
        }

        $dueIds = [];
        for ($index = 100; $index < 104; $index++) {
            $word = $this->word($index);
            $dueIds[] = $word->id;
            $user->wordProgress()->create(['word_id' => $word->id])->forceFill([
                'learned_at' => $time->subWeek(),
                'next_review_at' => $time->subDay(),
            ])->save();
        }
        $future = $this->word(104);
        $user->wordProgress()->create(['word_id' => $future->id])->forceFill([
            'learned_at' => $time->subDay(),
            'next_review_at' => $time->addDays(2),
        ])->save();

        $session = $this->postJson('/api/study-sessions', ['mode' => 'mixed', 'word_limit' => 30])
            ->assertCreated()->assertJsonCount(63, 'cards')->json();
        $cards = collect($session['cards']);
        $learning = $cards->where('kind', 'learning');
        $pairs = $learning->groupBy('word.id');
        $expected = $words->slice(70, 24)->pluck('id')->all();
        $this->assertCount(60, $learning);
        $this->assertCount(30, $pairs);
        $this->assertEmpty(array_diff($expected, $pairs->keys()->all()));
        $this->assertEmpty(array_diff($pairs->keys()->all(), array_keys($priorities)));
        foreach ($pairs as $wordId => $pair) {
            $this->assertEqualsCanonicalizing(['en_ru', 'ru_en'], $pair->pluck('direction')->all());
            $priorities[$wordId][0] += 2;
            $priorities[$wordId][1] = $time->addSeconds($pair->last()['id'])->getTimestamp();
        }
        $reviews = $cards->where('kind', 'review')->pluck('word.id')->all();
        $this->assertCount(3, $reviews);
        $this->assertEmpty(array_diff($reviews, $dueIds));

        $presentations = $cards->map(function (array $card) use ($time): array {
            $shownAt = $time->addSeconds($card['id']);

            return [
                'card_id' => $card['id'],
                'shown_at' => $shownAt->toISOString(),
                'answer' => ['option_id' => $card['answer_id'], 'at' => $shownAt->addSecond()->toISOString()],
            ];
        })->all();
        $this->travelTo($time->addMinutes(2));
        $this->postJson("/api/study-sessions/{$session['id']}/completion", [
            'reason' => 'completed',
            'presentations' => $presentations,
        ])->assertOk()->assertJsonPath('shown', 63)->assertJsonPath('correct', 63);

        $next = $this->postJson('/api/study-sessions', ['mode' => 'en', 'word_limit' => 30])
            ->assertCreated()->json('cards');
        asort($priorities);
        $expectedNext = array_slice(array_keys($priorities), 0, 24);
        $selectedNext = collect($next)->where('kind', 'learning')->pluck('word.id')->all();
        $this->assertCount(30, array_unique($selectedNext));
        $this->assertEmpty(array_diff($expectedNext, $selectedNext));
        $this->assertEmpty(array_diff($selectedNext, array_keys($priorities)));
    }

    public function test_omitted_null_and_oversized_limits_use_all_active_words(): void
    {
        $this->seed(StarterWordSeeder::class);
        $wordIds = Word::orderBy('id')->limit(4)->pluck('id')->all();
        $this->actingAs(User::factory()->create())->postJson('/api/study-words', ['word_ids' => $wordIds])->assertOk();

        foreach ([[], ['word_limit' => null], ['word_limit' => 100]] as $limit) {
            $cards = $this->postJson('/api/study-sessions', ['mode' => 'en', ...$limit])
                ->assertCreated()->assertJsonCount(4, 'cards')->json('cards');
            $this->assertEqualsCanonicalizing($wordIds, array_column(array_column($cards, 'word'), 'id'));
        }
    }

    public function test_limit_requires_a_positive_integer(): void
    {
        $this->actingAs(User::factory()->create());
        foreach ([0, -1, 1.5, true, '30', 'Все'] as $limit) {
            $this->postJson('/api/study-sessions', ['mode' => 'mixed', 'word_limit' => $limit])
                ->assertUnprocessable()->assertJsonValidationErrors(['word_limit']);
        }
    }

    private function word(int $index): Word
    {
        return Word::create([
            'english' => "fixture $index",
            'russian' => "тестовое слово $index",
            'ipa' => '/ˈfɪkstʃə/',
            'level' => 'A1',
            'frequency_rank' => $index + 1,
            'part_of_speech' => 'noun',
        ]);
    }
}
