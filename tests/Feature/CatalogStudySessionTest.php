<?php

namespace Tests\Feature;

use App\Models\StudySession;
use App\Models\User;
use App\Models\UserWordProgress;
use App\Models\Word;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;

class CatalogStudySessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_learning_samples_two_of_five_slots_and_can_repeat_a_word_from_the_previous_approach(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create();
        $ids = [];
        foreach (range(1, 10) as $index) {
            $word = $this->word("sample $index");
            $shown = match (true) {
                $index <= 3 => ($index - 1) * 3,
                $index <= 7 => 18,
                default => 25,
            };
            $this->progress($user, $word, ['shown_count' => $shown]);
            $ids[$index] = $word->id;
        }
        $this->instance(Randomizer::class, new Randomizer(new Mt19937(1)));
        $this->actingAs($user);

        $input = ['mode' => 'en', 'word_limit' => 5, 'catalog' => ['section' => 'A0', 'status' => 'learning']];
        $this->preview($input, 5, 5, 0);
        $first = $this->start($input);
        $this->assertEqualsCanonicalizing([$ids[1], $ids[2], $ids[3], $ids[5], $ids[7]], $this->wordIds($first));

        $presentations = array_map(fn (array $card) => [
            'card_id' => $card['id'], 'shown_at' => now()->toISOString(),
            'answer' => ['option_id' => $card['answer_id'], 'at' => now()->toISOString()],
        ], $first['cards']);
        $this->postJson('/api/study-sessions/'.$first['id'].'/completion', ['reason' => 'completed', 'presentations' => $presentations])
            ->assertOk()->assertJsonPath('correct', 5);
        $this->assertSame(19, $user->wordProgress()->where('word_id', $ids[7])->sole()->shown_count);

        $this->preview($input, 5, 5, 0);
        $second = $this->start($input);
        $this->assertEqualsCanonicalizing([$ids[1], $ids[2], $ids[3], $ids[4], $ids[7]], $this->wordIds($second));
    }

    public function test_learning_uses_adaptive_quotas_and_draws_from_the_next_twice_as_many_cards(): void
    {
        $user = User::factory()->create();
        $ids = [];
        foreach (range(1, 132) as $index) {
            $word = $this->word("quota $index");
            $this->progress($user, $word);
            $ids[] = $word->id;
        }
        $this->actingAs($user);
        $base = ['mode' => 'en', 'catalog' => ['section' => 'A0', 'status' => 'learning']];

        foreach ([[5, 3, 2], [10, 7, 3], [20, 16, 4], [50, 41, 9], [100, 84, 16]] as [$slots, $priority, $random]) {
            $window = array_slice($ids, $priority, 2 * $random, preserve_keys: true);
            $expectedDraw = (new Randomizer(new Mt19937($slots)))->pickArrayKeys($window, $random);
            $this->instance(Randomizer::class, new Randomizer(new Mt19937($slots)));

            $input = $base + ['word_limit' => $slots];
            $this->preview($input, $slots, $slots, 0);
            $selected = $this->wordIds($this->start($input));
            $this->assertCount($slots, array_unique($selected));
            $this->assertEqualsCanonicalizing([
                ...array_slice($ids, 0, $priority),
                ...array_intersect_key($window, array_flip($expectedDraw)),
            ], $selected);
        }

        $this->assertEqualsCanonicalizing($ids, $this->wordIds($this->start($base + ['word_limit' => 132])));
    }

    public function test_learning_splits_slots_between_priority_random_and_oldest_omitted_words(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create();
        $ordinary = [];
        foreach (range(1, 120) as $index) {
            $word = $this->word("ordinary $index");
            $this->progress($user, $word);
            $ordinary[] = $word->id;
        }
        $old = [];
        foreach ([24, 60, 15, 42, 30] as $days) {
            $word = $this->word("omitted for $days days");
            $this->progress($user, $word, ['shown_count' => 40, 'last_shown_at' => now()->subDays($days)]);
            $this->completedSession($user, $days, [$word->id]);
            $old[] = $word->id;
        }
        $oldestFirst = [$old[1], $old[3], $old[4], $old[0], $old[2]];
        $anchor = $this->word('recent in another section', 'B1');
        foreach ([3, 2, 1] as $days) {
            $this->completedSession($user, $days, [$anchor->id], $old);
        }
        $this->actingAs($user);
        $base = ['mode' => 'en', 'catalog' => ['section' => 'A0', 'status' => 'learning']];

        $quotas = [
            5 => [3, 1, 1],
            10 => [7, 2, 1],
            20 => [16, 3, 1],
            30 => [24, 4, 2],
            40 => [33, 5, 2],
            60 => [50, 7, 3],
            80 => [67, 9, 4],
            100 => [84, 11, 5],
        ];
        foreach ($quotas as $slots => [$priority, $random, $byAge]) {
            $window = array_slice($ordinary, $priority, 2 * ($random + $byAge), preserve_keys: true);
            $draw = (new Randomizer(new Mt19937($slots)))->pickArrayKeys($window, $random);
            $this->instance(Randomizer::class, new Randomizer(new Mt19937($slots)));

            $input = $base + ['word_limit' => $slots];
            $this->preview($input, $slots, $slots, 0);
            $selected = $this->wordIds($this->start($input));
            $this->assertCount($slots, array_unique($selected));
            $this->assertEqualsCanonicalizing([
                ...array_slice($ordinary, 0, $priority),
                ...array_intersect_key($window, array_flip($draw)),
                ...array_slice($oldestFirst, 0, $byAge),
            ], $selected);
        }

        $this->assertEqualsCanonicalizing([...$ordinary, ...$old], $this->wordIds($this->start($base + ['word_limit' => 125])));
    }

    public function test_oldest_word_with_forty_shows_enters_only_after_three_nonempty_sessions(): void
    {
        $this->freezeSecond();
        [$user, $anotherUser] = User::factory()->count(2)->create();
        $ids = [];
        foreach ([1, 2, 3, 8, 9, 10, 14, 15, 40, 40] as $index => $count) {
            $word = $this->word('sample '.($index + 1));
            $days = match ($index) {
                8 => 30,
                9 => 60,
                default => 2,
            };
            $this->progress($user, $word, ['shown_count' => $count, 'last_shown_at' => now()->subDays($days)]);
            $ids[] = $word->id;
        }
        $skipped = [$ids[8], $ids[9]];
        $shown = array_slice($ids, 3, 5);
        $this->completedSession($user, 4, [$shown[0]], $skipped);
        $this->completedSession($user, 3, [$shown[1]], $skipped);
        $this->completedSession($user, 1, [], $skipped);
        $this->completedSession($user, 0, [$ids[9]])->forceFill(['completed_at' => null])->save();
        foreach ([3, 2, 1] as $days) {
            $this->completedSession($anotherUser, $days, [$ids[9]]);
        }
        $this->actingAs($user);
        $base = ['mode' => 'en', 'word_limit' => 5];
        $catalog = ['catalog' => ['section' => 'A0', 'status' => 'learning']];
        $window = array_slice($ids, 3, 3, preserve_keys: true);
        $draw = (new Randomizer(new Mt19937(5)))->pickArrayKeys($window, 2);
        $this->instance(Randomizer::class, new Randomizer(new Mt19937(5)));
        $this->assertEqualsCanonicalizing([
            ...array_slice($ids, 0, 3), ...array_intersect_key($window, array_flip($draw)),
        ], $this->wordIds($this->start($base + $catalog)));

        $this->completedSession($user, 2, $shown, $skipped);
        $this->completedSession($user, 60, [$ids[9]]);
        $this->completedSession($user, 30, [$ids[8]]);
        $draw = (new Randomizer(new Mt19937(5)))->pickArrayKeys($window, 1);
        $expected = [...array_slice($ids, 0, 3), ...array_intersect_key($window, array_flip($draw)), $ids[9]];
        foreach ([$base + $catalog, $base] as $input) {
            $this->instance(Randomizer::class, new Randomizer(new Mt19937(5)));
            $this->assertEqualsCanonicalizing($expected, $this->wordIds($this->start($input)));
        }
    }

    public function test_learning_reuses_an_unfilled_age_slot_and_avoids_drawing_the_old_word_twice(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create();
        $ids = [];
        foreach (range(1, 39) as $index) {
            $word = $this->word("never shown $index");
            $this->progress($user, $word);
            $ids[] = $word->id;
        }
        $old = $this->word('old inside the random window');
        $this->progress($user, $old, ['shown_count' => 1, 'last_shown_at' => now()->subDays(10)]);
        $recent = $this->word('old but recently completed offline');
        $this->progress($user, $recent, ['shown_count' => 40, 'last_shown_at' => now()->subDays(20)]);
        $anchor = $this->word('recent elsewhere', 'B1');
        $this->completedSession($user, 10, [$old->id]);
        $this->completedSession($user, 3, [$recent->id], shownDaysAgo: 20);
        $this->completedSession($user, 2, [$anchor->id], [$recent->id]);
        $this->completedSession($user, 1, [$anchor->id], [$old->id, $recent->id]);

        $this->actingAs($user);
        $input = ['mode' => 'en', 'word_limit' => 40, 'catalog' => ['section' => 'A0', 'status' => 'learning']];
        $this->preview($input, 40, 40, 0);
        $this->assertEqualsCanonicalizing([...$ids, $old->id], $this->wordIds($this->start($input)));
    }

    public function test_other_sections_use_their_own_age_quota_and_eligible_methods(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create();
        $user->forceFill(['study_settings' => ['methods' => ['listening'], 'accent' => 'en-GB']])->save();
        $audio = ['en-GB' => ['url' => 'https://example.test/recording.mp3']];
        $local = $other = [];
        foreach (range(1, 21) as $index) {
            $word = $this->word("local audio $index");
            $word->update(['audio' => $audio]);
            $this->progress($user, $word);
            $local[] = $word->id;
        }
        foreach (range(1, 10) as $index) {
            $word = $this->word("outside audio $index", 'A1');
            $word->update(['audio' => $audio]);
            $this->progress($user, $word, $index < 9 ? [] : ['shown_count' => 40, 'last_shown_at' => now()->subDays($index)]);
            $other[] = $word->id;
        }
        $silent = $this->word('old without recording', 'A1');
        $this->progress($user, $silent, ['shown_count' => 40, 'last_shown_at' => now()->subDays(90)]);
        foreach ([3, 2, 1] as $days) {
            $this->completedSession($user, $days, [$local[0]], array_slice($other, -2));
        }

        $this->actingAs($user);
        $input = ['word_limit' => 26, 'catalog' => ['section' => 'A0', 'status' => 'learning']];
        $this->preview($input, 26, 21, 5);
        $cards = $this->start($input)['cards'];
        $selected = array_column(array_column($cards, 'word'), 'id');
        $this->assertCount(26, array_unique($selected));
        $this->assertEmpty(array_diff([...$local, ...array_slice($other, 0, 3), $other[9]], $selected));
        $this->assertCount(1, array_intersect([$other[8], $other[9], $silent->id], $selected));
        $this->assertSame(['listening'], array_unique(array_column($cards, 'method')));
    }

    public function test_hundred_learning_slots_use_the_hundredth_show_count_plus_the_enabled_methods(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['study_settings' => [
            'methods' => ['ru_card', 'en_card', 'listening', 'spelling'],
            'accent' => 'en-GB',
        ]])->save();
        $ids = [];
        foreach (range(1, 120) as $index) {
            $word = $this->word("cutoff $index");
            $word->update(['audio' => ['en-GB' => ['url' => 'https://example.test/recording.mp3']]]);
            $this->progress($user, $word, [
                'shown_count' => $index <= 100 ? 5 : ($index <= 112 ? 9 : 10),
            ]);
            $ids[] = $word->id;
        }
        $this->progress($user, $this->word('?!'), ['learned_at' => now()]);
        $this->actingAs($user);

        $window = array_slice($ids, 84, 28, preserve_keys: true);
        $expectedDraw = (new Randomizer(new Mt19937(1)))->pickArrayKeys($window, 16);
        $this->instance(Randomizer::class, new Randomizer(new Mt19937(1)));
        $input = ['word_limit' => 100, 'catalog' => ['section' => 'A0', 'status' => 'learning']];
        $this->preview($input, 100, 100, 0);
        $session = $this->start($input);
        $selected = array_unique($this->wordIds($session));
        $this->assertCount(400, $session['cards']);
        $this->assertCount(100, $selected);
        $this->assertEqualsCanonicalizing([
            ...array_slice($ids, 0, 84),
            ...array_intersect_key($window, array_flip($expectedDraw)),
        ], $selected);
        $this->assertNotEmpty(array_intersect($selected, array_slice($ids, 100, 12)));
        $this->assertEmpty(array_intersect($selected, array_slice($ids, 112)));

        $user->wordProgress()->whereIn('word_id', array_slice($ids, 100, 12))->update(['shown_count' => 10]);
        $this->assertEqualsCanonicalizing(array_slice($ids, 0, 100), array_unique($this->wordIds($this->start($input))));
    }

    public function test_one_learning_slot_uses_shows_then_last_show_then_word_id(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create();
        $words = collect(range(1, 5))->map(fn (int $index) => $this->word("priority $index"));
        foreach ($words->reverse() as $index => $word) {
            $this->progress($user, $word, [
                'shown_count' => $index < 3 ? 2 : 3,
                'last_shown_at' => now()->subDays([1, 5, 5, 12, 15][$index]),
            ]);
        }
        $this->actingAs($user);

        $input = ['mode' => 'en', 'word_limit' => 1];
        foreach ([[], ['catalog' => ['section' => 'A0', 'status' => 'learning']]] as $filter) {
            $this->assertSame([$words[1]->id], $this->wordIds($this->start($input + $filter)));
        }
    }

    public function test_learning_prefers_the_requested_section_and_fills_from_visible_learning_words(): void
    {
        $user = User::factory()->create();
        $local = $other = [];
        foreach (range(1, 32) as $index) {
            $word = $this->word("local $index");
            $this->progress($user, $word, ['shown_count' => 33 - $index]);
            $local[] = $word->id;
        }
        foreach (range(1, 20) as $index) {
            $word = $this->word("elsewhere $index", 'A1');
            $this->progress($user, $word, ['shown_count' => intdiv($index, 4), 'last_shown_at' => now()->addSeconds($index)]);
            $other[] = $word->id;
        }
        $foreign = User::factory()->create()->personalWords()->create(['english' => 'foreign', 'russian' => 'чужое', 'level' => 'A0']);
        $deleted = $this->word('retired');
        $this->progress($user, $foreign);
        $this->progress($user, $deleted);
        $deleted->delete();

        $this->actingAs($user);
        $input = ['mode' => 'en', 'catalog' => ['section' => 'A0', 'status' => 'learning']];
        $this->preview($input + ['word_limit' => 20], 20, 20, 0);
        $twenty = $this->wordIds($this->start($input + ['word_limit' => 20]));
        $this->assertCount(20, array_unique($twenty));
        $this->assertEmpty(array_diff($twenty, $local));
        $this->assertEmpty(array_diff(array_slice($local, -16), $twenty));
        $this->assertEmpty(array_diff($twenty, array_slice($local, -24)));

        $this->preview($input + ['word_limit' => 50], 50, 32, 18);
        $this->instance(Randomizer::class, new Randomizer(new Mt19937(7)));
        $fifty = $this->wordIds($this->start($input + ['word_limit' => 50]));
        $window = array_slice($other, 14, 8, preserve_keys: true);
        $expectedDraw = (new Randomizer(new Mt19937(7)))->pickArrayKeys($window, 4);
        $this->assertCount(50, array_unique($fifty));
        $this->assertEqualsCanonicalizing([
            ...$local,
            ...array_slice($other, 0, 14),
            ...array_intersect_key($window, array_flip($expectedDraw)),
        ], $fifty);

        $tableOptions = ['search' => 'no matches', 'sort' => 'id', 'direction' => 'desc', 'page' => 2];
        $this->preview($input + $tableOptions + ['word_limit' => 50], 50, 32, 18);
        $this->instance(Randomizer::class, new Randomizer(new Mt19937(7)));
        $this->assertEqualsCanonicalizing($fifty, $this->wordIds($this->start($input + $tableOptions + ['word_limit' => 50])));

        $this->preview($input + ['word_limit' => 80], 52, 32, 20);
        $this->assertEqualsCanonicalizing([...$local, ...$other], $this->wordIds($this->start($input + ['word_limit' => 80])));
        $this->preview($input, 32, 32, 0);
        $this->preview(['mode' => 'en', 'word_limit' => 80, 'catalog' => ['section' => 'all', 'status' => 'learning']], 52, 52, 0);
    }

    public function test_all_statuses_include_only_marked_new_words_and_add_in_section_scheduled_reviews(): void
    {
        $user = User::factory()->create();
        $local = $outside = [];
        foreach (range(1, 4) as $index) {
            $word = $this->word("active local $index");
            $this->progress($user, $word);
            $local[] = $word->id;
        }
        foreach (range(1, 8) as $index) {
            $word = $this->word("active outside $index", 'A1');
            $this->progress($user, $word, ['shown_count' => $index]);
            $outside[] = $word->id;
        }
        $marked = $this->word('marked');
        $unmarked = $this->word('unmarked');
        $markedOutside = $this->word('marked outside', 'A1');
        $review = $this->word('review local');
        $reviewOutside = $this->word('review outside', 'A1');
        $this->progress($user, $review, ['learned_at' => now()->subWeek(), 'next_review_at' => now()->subDay()]);
        $this->progress($user, $reviewOutside, ['learned_at' => now()->subWeek(), 'next_review_at' => now()->subDays(2)]);

        $this->actingAs($user);
        $input = [
            'mode' => 'en', 'word_limit' => 10,
            'catalog' => ['section' => 'A0', 'status' => 'all', 'selected_ids' => [$marked->id, $markedOutside->id]],
        ];
        $this->preview($input, 10, 5, 5, 1);
        $this->assertDatabaseMissing('user_word_progress', ['user_id' => $user->id, 'word_id' => $marked->id]);
        $cards = collect($this->start($input)['cards']);
        $this->assertSame([$review->id], $cards->where('kind', 'review')->pluck('word.id')->all());
        $learning = $cards->where('kind', 'learning')->pluck('word.id')->all();
        $this->assertCount(10, array_unique($learning));
        $this->assertEmpty(array_diff($learning, [$marked->id, ...$local, ...$outside]));
        $this->assertEmpty(array_diff([$marked->id, ...$local, ...array_slice($outside, 0, 3)], $learning));
        $this->assertDatabaseHas('user_word_progress', ['user_id' => $user->id, 'word_id' => $marked->id, 'learned_at' => null]);
        $this->assertDatabaseMissing('user_word_progress', ['user_id' => $user->id, 'word_id' => $unmarked->id]);
        $this->assertDatabaseMissing('user_word_progress', ['user_id' => $user->id, 'word_id' => $markedOutside->id]);
    }

    public function test_preview_matches_the_draw_and_reviews_when_listening_is_optional(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['study_settings' => ['methods' => ['en_card', 'listening'], 'accent' => 'en-GB']])->save();
        $recording = ['en-GB' => ['url' => 'https://example.test/recording.mp3']];
        $words = collect(range(0, 5))->map(fn (int $index) => $this->word("mixed $index"));
        foreach ($words as $index => $word) {
            $this->progress($user, $word, ['shown_count' => $index]);
        }
        $words[3]->update(['audio' => $recording]);
        $review = $this->word('scheduled review');
        $this->progress($user, $review, ['learned_at' => now()->subWeek(), 'next_review_at' => now()->subDay()]);
        $this->actingAs($user);

        $input = [
            'word_limit' => 5,
            'catalog' => ['section' => 'A0', 'status' => 'all'],
            'reviews' => ['min_gap' => 6, 'max_gap' => 6, 'horizon' => 60],
        ];
        for ($draw = 0; $draw < 4; $draw++) {
            $request = $input + ['request_id' => (string) Str::uuid()];
            $preview = $this->postJson('/api/study-sessions/preview', $request)
                ->assertOk()->assertJsonPath('word_count', 5)->json();
            $cards = collect($this->start($request)['cards']);
            $mainCount = $cards->where('kind', 'learning')->count();
            $this->assertSame($mainCount, $preview['learning_task_count']);
            $this->assertSame($cards->where('kind', 'review')->count(), $preview['review_task_count']);
            $this->assertSame((int) ($mainCount === 6), $preview['review_task_count']);
        }

        $user->wordProgress()->whereIn('word_id', [$words[4]->id, $words[5]->id])->update(['shown_count' => 10]);
        $request = ['word_limit' => 4, 'catalog' => $input['catalog'], 'request_id' => (string) Str::uuid()];
        $this->postJson('/api/study-sessions/preview', $request)->assertOk()
            ->assertJsonPath('word_count', 4)->assertJsonPath('learning_task_count', 5)->assertJsonPath('review_task_count', 1);
        $second = $this->start($request);
        $cards = collect($second['cards']);
        $this->assertCount(5, array_unique($this->wordIds($second)));
        $this->assertContains($words[3]->id, $this->wordIds($second));
        $this->assertGreaterThanOrEqual(5, $cards->where('kind', 'learning')->count());
        $this->assertSame([$review->id], $cards->where('kind', 'review')->pluck('word.id')->all());
    }

    public function test_learned_review_orders_due_and_then_least_recently_reviewed_and_preserves_learned_status(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create();
        $local = $progress = [];
        foreach (range(0, 11) as $index) {
            $word = $this->word("review $index");
            $local[] = $word->id;
            $progress[] = $this->progress($user, $word, [
                'learned_at' => now()->subWeeks(2),
                'next_review_at' => $index < 2 ? now()->subDays($index + 1) : now()->addWeek(),
                'last_shown_at' => $index === 2 ? now()->subDay() : now()->subDays(3),
            ]);
        }
        $outside = $this->word('review from elsewhere', 'A1');
        $this->progress($user, $outside, ['learned_at' => now()->subWeek(), 'next_review_at' => now()->subDays(5)]);
        $history = $user->studySessions()->create([
            'mode' => 'en',
            'cards' => [
                ['id' => 1, 'kind' => 'review', 'word' => ['id' => $local[2]]],
                ['id' => 2, 'kind' => 'review', 'word' => ['id' => $local[3]]],
                ['id' => 3, 'kind' => 'learning', 'word' => ['id' => $local[2]]],
            ],
        ]);
        $history->forceFill([
            'completed_at' => now(),
            'history' => ['presentations' => [
                ['card_id' => 1, 'shown_at' => now()->subDays(10)->toISOString()],
                ['card_id' => 2, 'shown_at' => now()->subDays(3)->toISOString()],
                ['card_id' => 3, 'shown_at' => now()->subDay()->toISOString()],
            ]],
        ])->save();

        $this->actingAs($user);
        $input = ['mode' => 'en', 'word_limit' => 50, 'catalog' => ['section' => 'A0', 'status' => 'learned']];
        $this->preview($input, 12, 12, 0);
        $session = $this->start($input);
        $this->assertSame([$local[1], $local[0], ...array_slice($local, 4), $local[2], $local[3]], $this->wordIds($session));
        $this->assertSame(['review'], array_values(array_unique(array_column($session['cards'], 'kind'))));
        $presentations = array_map(fn (array $card) => [
            'card_id' => $card['id'], 'shown_at' => now()->toISOString(),
            'answer' => ['option_id' => $card['answer_id'], 'at' => now()->toISOString()],
        ], $session['cards']);
        $this->postJson('/api/study-sessions/'.$session['id'].'/completion', ['reason' => 'completed', 'presentations' => $presentations])
            ->assertOk()->assertJsonPath('correct', 12)->assertJsonPath('relearning', 0);
        $this->assertTrue($progress[0]->fresh()->learned_at->equalTo($progress[0]->learned_at));
        $this->assertTrue($progress[2]->fresh()->learned_at->equalTo($progress[2]->learned_at));
        $this->assertSame(1, $progress[0]->fresh()->review_step);
        $this->assertTrue($progress[2]->fresh()->next_review_at->equalTo($progress[2]->next_review_at));
        $this->assertSame(1, $progress[2]->fresh()->shown_count);
    }

    public function test_new_personal_words_enter_study_only_if_in_the_created_approach_and_request_retries_are_safe(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $unmarked = $user->personalWords()->create(['english' => 'unmarked', 'russian' => 'не отмечено']);
        $marked = $user->personalWords()->create(['english' => 'marked', 'russian' => 'отмечено']);
        $foreign = $other->personalWords()->create(['english' => 'foreign', 'russian' => 'чужое']);
        foreach (range(1, 4) as $index) {
            $this->word("distractor $index");
        }
        $this->actingAs($user);
        $input = [
            'mode' => 'en', 'word_limit' => 1, 'request_id' => (string) Str::uuid(),
            'catalog' => ['section' => 'mine', 'status' => 'new', 'selected_ids' => [$foreign->id, $marked->id]],
        ];
        $this->preview($input, 1, 1, 0, 1);
        $this->assertSame(0, $user->wordProgress()->count());
        $session = $this->start($input);
        $this->assertSame([$marked->id], $this->wordIds($session));
        $this->assertSame($marked->id, $user->wordProgress()->sole()->word_id);
        $this->assertNull($user->wordProgress()->sole()->learned_at);
        $this->assertSame($session, $this->start($input));
        $this->assertSame(1, $user->studySessions()->count());
        $this->assertSame(1, $user->wordProgress()->count());
        $this->getJson('/api/words?source=mine&status=new')->assertOk()->assertJsonPath('data.0.id', $unmarked->id);
        $this->getJson('/api/words?source=mine&status=learning')->assertOk()->assertJsonPath('data.0.id', $marked->id);
    }

    public function test_new_listening_words_and_fallback_require_recordings(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['study_settings' => ['methods' => ['listening'], 'accent' => 'en-GB']])->save();
        $silent = $this->word('silent');
        $new = $this->word('recorded');
        $outside = $this->word('recorded elsewhere', 'A1');
        $silentOutside = $this->word('silent elsewhere', 'A1');
        $newOutside = $this->word('new elsewhere', 'A1');
        foreach ([$new, $outside, $newOutside] as $word) {
            $word->update(['audio' => ['en-GB' => ['url' => 'https://example.test/recording.mp3']]]);
        }
        $this->progress($user, $outside);
        $this->progress($user, $silentOutside);
        $this->actingAs($user);

        $input = ['word_limit' => 5, 'catalog' => ['section' => 'A0', 'status' => 'new', 'selected_ids' => [$silent->id]]];
        $this->preview($input, 2, 1, 1, 1);
        $session = $this->start($input);
        $this->assertEqualsCanonicalizing([$new->id, $outside->id], $this->wordIds($session));
        $this->assertSame(['listening', 'listening'], array_column($session['cards'], 'method'));
        $this->assertEqualsCanonicalizing([$new->id, $outside->id, $silentOutside->id], $user->wordProgress()->pluck('word_id')->all());
    }

    public function test_new_words_keep_marked_then_catalog_order_when_limited(): void
    {
        $user = User::factory()->create();
        $words = collect(range(1, 10))->map(fn (int $index) => $this->word("new $index"));
        $marked = $words->last()->id;
        $this->instance(Randomizer::class, new Randomizer(new Mt19937(1)));
        $this->actingAs($user);

        $input = ['mode' => 'en', 'word_limit' => 5, 'catalog' => ['section' => 'A0', 'status' => 'new', 'selected_ids' => [$marked]]];
        $this->preview($input, 5, 5, 0, 5);
        $expected = [$marked, ...$words->take(4)->pluck('id')->all()];
        $this->assertEqualsCanonicalizing($expected, $this->wordIds($this->start($input)));
        $this->assertEqualsCanonicalizing($expected, $user->wordProgress()->pluck('word_id')->all());
    }

    public function test_an_empty_selection_or_failed_card_generation_does_not_add_progress(): void
    {
        $user = User::factory()->create();
        $user->personalWords()->create(['english' => 'one', 'russian' => 'один']);
        $this->actingAs($user);
        $empty = ['catalog' => ['section' => 'mine', 'status' => 'learned']];
        $this->preview($empty, 0, 0, 0);
        $this->postJson('/api/study-sessions', $empty)->assertUnprocessable()->assertJsonValidationErrors('words');
        $this->postJson('/api/study-sessions', ['catalog' => ['section' => 'mine', 'status' => 'new']])
            ->assertUnprocessable()->assertJsonValidationErrors('words');
        $this->assertSame(0, $user->studySessions()->count());
        $this->assertSame(0, $user->wordProgress()->count());
    }

    private function word(string $name, string $level = 'A0'): Word
    {
        return Word::create(['english' => $name, 'russian' => 'перевод '.$name, 'level' => $level]);
    }

    private function progress(User $user, Word $word, array $fields = []): UserWordProgress
    {
        $progress = $user->wordProgress()->create(['word_id' => $word->id]);
        $progress->forceFill($fields)->save();

        return $progress->refresh();
    }

    private function completedSession(User $user, int $daysAgo, array $shown, array $skipped = [], ?int $shownDaysAgo = null): StudySession
    {
        $cards = $presentations = [];
        $shownAt = now()->subDays($shownDaysAgo ?? $daysAgo)->toISOString();
        foreach ([...$shown, ...$skipped] as $index => $wordId) {
            $cardId = $index + 1;
            $cards[] = ['id' => $cardId, 'word' => ['id' => $wordId]];
            if ($index < count($shown)) {
                $presentations[] = ['card_id' => $cardId, 'shown_at' => $shownAt];
            }
        }

        $session = $user->studySessions()->make(['mode' => 'en', 'cards' => $cards]);
        $session->forceFill(['completed_at' => now()->subDays($daysAgo), 'history' => ['presentations' => $presentations]])->save();

        return $session;
    }

    private function preview(array $input, int $total, int $section, int $other, int $new = 0): void
    {
        $this->postJson('/api/study-sessions/preview', $input)->assertOk()->assertJson([
            'word_count' => $total, 'section_count' => $section, 'other_count' => $other, 'new_count' => $new,
        ]);
    }

    private function start(array $input): array
    {
        return $this->postJson('/api/study-sessions', $input)->assertCreated()->json();
    }

    private function wordIds(array $session): array
    {
        return array_column(array_column($session['cards'], 'word'), 'id');
    }
}
