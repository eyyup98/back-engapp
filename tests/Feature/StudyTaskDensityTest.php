<?php

namespace Tests\Feature;

use App\Models\StudySession;
use App\Models\User;
use App\Models\Word;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudyTaskDensityTest extends TestCase
{
    use RefreshDatabase;

    private const METHODS = ['ru_card', 'en_card', 'listening', 'spelling'];

    public function test_defaults_and_saved_task_density_are_account_specific(): void
    {
        [$fresh, $legacy] = User::factory()->count(2)->create();
        $previous = ['methods' => ['ru_card', 'en_card'], 'accent' => 'en-US'];
        $legacy->forceFill(['study_settings' => $previous])->save();
        $this->actingAs($fresh)->getJson('/api/me')->assertJsonPath('user.study_settings.tasks_per_word', 'all');
        $this->actingAs($legacy)->getJson('/api/me')->assertJsonPath('user.study_settings.tasks_per_word', 'all');

        $this->patchJson('/api/study-settings', $previous + ['tasks_per_word' => 'one'])
            ->assertOk()->assertJsonPath('study_settings.tasks_per_word', 'one');
        $this->getJson('/api/me')->assertJsonPath('user.study_settings.tasks_per_word', 'one');
        $this->assertSame('one', $legacy->fresh()->study_settings['tasks_per_word']);
        $this->patchJson('/api/study-settings', $previous)->assertOk()->assertJsonPath('study_settings.tasks_per_word', 'one');
        $this->patchJson('/api/study-settings', $previous + ['tasks_per_word' => 'two'])
            ->assertUnprocessable()->assertJsonValidationErrors('tasks_per_word');
        $this->actingAs($fresh)->getJson('/api/me')->assertJsonPath('user.study_settings.tasks_per_word', 'all');
    }

    public function test_twenty_words_get_all_available_tasks_or_one_balanced_task_each(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['study_settings' => ['methods' => self::METHODS, 'accent' => 'en-GB']])->save();
        $words = $this->words($user, 20);
        $this->actingAs($user);

        $full = $this->startAndVerifyPreview($this->catalogInput(), 80, 0);
        foreach (collect($full['cards'])->groupBy('word.id') as $cards) {
            $this->assertEqualsCanonicalizing(self::METHODS, $cards->pluck('method')->all());
        }
        $this->assertCount(20, collect($full['cards'])->groupBy('word.id'));

        $this->settings('one');
        $single = $this->startAndVerifyPreview($this->catalogInput(), 20, 0);
        $this->assertOnePerWord($single, $words);
        $this->assertEqualsCanonicalizing([5, 5, 5, 5], array_values($this->counts($single)));
        $this->assertSame($single['cards'], StudySession::findOrFail($single['id'])->cards);

        $methods = ['ru_card', 'en_card', 'spelling'];
        $this->settings('all', $methods);
        $this->startAndVerifyPreview($this->catalogInput(), 60, 0);
        $this->settings('one', $methods);
        $three = $this->startAndVerifyPreview($this->catalogInput(), 20, 0);
        $this->assertOnePerWord($three, $words);
        $this->assertEqualsCanonicalizing([7, 7, 6], array_values($this->counts($three)));
    }

    public function test_unavailable_listening_slots_are_redistributed_evenly(): void
    {
        $user = User::factory()->create();
        $words = $this->words($user, 2);
        $this->actingAs($user);
        $this->settings('all');
        $this->startAndVerifyPreview($this->catalogInput(), 62, 0);

        $this->settings('one');
        $packet = $this->startAndVerifyPreview($this->catalogInput(), 20, 0);
        $this->assertOnePerWord($packet, $words);
        $this->assertEquals(['ru_card' => 6, 'en_card' => 6, 'listening' => 2, 'spelling' => 6], $this->counts($packet));
        $this->assertEqualsCanonicalizing($words->take(2)->pluck('id')->all(),
            collect($packet['cards'])->where('method', 'listening')->pluck('word.id')->all());
    }

    public function test_only_saved_presentations_influence_the_next_method(): void
    {
        $user = User::factory()->create();
        $words = $this->words($user, 20);
        $tableId = $words->first()->id;
        $this->actingAs($user);
        $this->settings('all');
        $earlier = $this->startAndVerifyPreview($this->catalogInput(), 80, 0);
        $tableTasks = collect($earlier['cards'])->where('word.id', $tableId);
        $this->assertCount(4, $tableTasks);
        $this->complete($earlier['id'], $tableTasks->where('method', '!=', 'spelling'));

        $this->settings('one');
        $next = $this->startAndVerifyPreview($this->catalogInput(), 20, 0);
        $this->assertOnePerWord($next, $words);
        $this->assertSame('spelling', collect($next['cards'])->sole('word.id', $tableId)['method']);
    }

    public function test_five_spelling_slots_go_to_words_that_have_not_seen_spelling(): void
    {
        $user = User::factory()->create();
        $words = $this->words($user, 20);
        $waiting = $words->take(8)->pluck('id')->all();
        $this->actingAs($user);
        $this->settings('all');
        $earlier = $this->startAndVerifyPreview($this->catalogInput(), 80, 0);
        $this->complete($earlier['id'], collect($earlier['cards'])->whereIn('word.id', $waiting)->where('method', '!=', 'spelling'));

        $this->settings('one');
        $packet = $this->startAndVerifyPreview($this->catalogInput(), 20, 0);
        $this->assertOnePerWord($packet, $words);
        $this->assertEqualsCanonicalizing([5, 5, 5, 5], array_values($this->counts($packet)));
        $spelling = collect($packet['cards'])->where('method', 'spelling')->pluck('word.id')->all();
        $this->assertCount(5, $spelling);
        $this->assertEmpty(array_diff($spelling, $waiting));
    }

    public function test_history_decides_which_method_gets_the_extra_slot(): void
    {
        $user = User::factory()->create();
        $words = $this->words($user, 0, 4);
        Word::create(['english' => 'spare', 'russian' => 'запасной', 'level' => 'A0']);
        $methods = ['ru_card', 'en_card', 'spelling'];
        $this->actingAs($user);
        $this->settings('all', $methods);
        $input = $this->catalogInput(4);
        $earlier = $this->startAndVerifyPreview($input, 12, 0);
        $remaining = array_combine($words->pluck('id')->all(), ['spelling', 'spelling', 'ru_card', 'en_card']);
        $this->complete($earlier['id'], collect($earlier['cards'])->filter(fn (array $card) => $card['method'] !== $remaining[$card['word']['id']]));

        $this->settings('one', $methods);
        $packet = $this->startAndVerifyPreview($input, 4, 0);
        $this->assertEquals($remaining, collect($packet['cards'])->pluck('method', 'word.id')->all());
    }

    public function test_seen_methods_use_count_then_recency_including_legacy_history_of_this_account(): void
    {
        [$user, $other] = User::factory()->count(2)->create();
        $table = $this->words($user, 0, 5)->first();
        $this->legacyPresentations($user, $table, 'ru_en', [10, 5]);
        $this->legacyPresentations($user, $table, 'en_ru', [1]);
        $this->legacyPresentations($other, $table, 'en_ru', [4, 3]);
        $this->actingAs($user);
        $this->settings('one', ['ru_card', 'en_card']);
        $input = $this->catalogInput(1);
        $this->assertSame('en_card', $this->startAndVerifyPreview($input, 1, 0)['cards'][0]['method']);

        $this->legacyPresentations($user, $table, 'en_ru', [2]);
        $this->assertSame('ru_card', $this->startAndVerifyPreview($input, 1, 0)['cards'][0]['method']);
    }

    public function test_planned_reviews_are_prepared_on_top_of_twenty_main_tasks(): void
    {
        $user = User::factory()->create();
        $words = $this->words($user, 20);
        $due = [];
        foreach (range(1, 2) as $index) {
            $word = Word::create(['english' => "review $index", 'russian' => "повтор $index", 'level' => 'A0']);
            $user->wordProgress()->create(['word_id' => $word->id])->forceFill([
                'learned_at' => now()->subWeek(), 'next_review_at' => now()->subDay(),
            ])->save();
            $due[] = $word->id;
        }
        $this->actingAs($user);
        $this->settings('one');
        $input = $this->catalogInput(20, 'all') + ['reviews' => ['min_gap' => 5, 'max_gap' => 10, 'horizon' => 60]];
        $packet = $this->startAndVerifyPreview($input, 20, 2);
        $main = collect($packet['cards'])->where('kind', 'learning')->values()->all();
        $this->assertOnePerWord(['cards' => $main], $words);
        $this->assertEqualsCanonicalizing($due, collect($packet['cards'])->where('kind', 'review')->pluck('word.id')->all());
    }

    private function words(User $user, int $recordings, int $count = 20): Collection
    {
        return collect(range(1, $count))->map(function (int $index) use ($user, $recordings): Word {
            $word = Word::create([
                'english' => $index === 1 ? 'table' : "word $index",
                'russian' => "перевод $index",
                'level' => 'A0',
                'audio' => $index <= $recordings ? ['en-GB' => ['url' => 'https://example.test/recording.mp3']] : null,
            ]);
            $user->wordProgress()->create(['word_id' => $word->id]);

            return $word;
        });
    }

    private function settings(string $tasksPerWord, array $methods = self::METHODS): void
    {
        $this->patchJson('/api/study-settings', [
            'methods' => $methods, 'accent' => 'en-GB', 'tasks_per_word' => $tasksPerWord,
        ])->assertOk();
    }

    private function catalogInput(int $wordLimit = 20, string $status = 'learning'): array
    {
        return ['catalog' => ['section' => 'A0', 'status' => $status], 'word_limit' => $wordLimit];
    }

    private function startAndVerifyPreview(array $input, int $mainCount, int $reviewCount): array
    {
        $input['request_id'] = (string) Str::uuid();
        $this->postJson('/api/study-sessions/preview', $input)->assertOk()
            ->assertJsonPath('word_count', $input['word_limit'])
            ->assertJsonPath('learning_task_count', $mainCount)
            ->assertJsonPath('review_task_count', $reviewCount);
        $packet = $this->postJson('/api/study-sessions', $input)->assertCreated()->json();
        $this->assertCount($mainCount + $reviewCount, $packet['cards']);

        return $packet;
    }

    private function complete(string $sessionId, Collection $shown): void
    {
        $presentations = $shown->values()->map(fn (array $card) => ['card_id' => $card['id'], 'shown_at' => now()->toISOString()]);
        $this->postJson('/api/study-sessions/'.$sessionId.'/completion', ['reason' => 'early', 'presentations' => $presentations->all()])
            ->assertOk()->assertJsonPath('shown', $shown->count());
    }

    private function legacyPresentations(User $user, Word $word, string $direction, array $daysAgo): void
    {
        $cards = $presentations = [];
        foreach ($daysAgo as $index => $days) {
            $cards[] = ['id' => $index + 1, 'word' => ['id' => $word->id], 'direction' => $direction, 'kind' => 'learning'];
            $presentations[] = ['card_id' => $index + 1, 'shown_at' => now()->subDays($days)->toISOString()];
        }
        $session = $user->studySessions()->create(['mode' => 'mixed', 'cards' => $cards]);
        $session->forceFill(['completed_at' => now(), 'history' => ['presentations' => $presentations]])->save();
    }

    private function assertOnePerWord(array $packet, Collection $words): void
    {
        $this->assertEqualsCanonicalizing($words->pluck('id')->all(), array_column(array_column($packet['cards'], 'word'), 'id'));
    }

    private function counts(array $packet): array
    {
        return collect($packet['cards'])->countBy('method')->all();
    }
}
