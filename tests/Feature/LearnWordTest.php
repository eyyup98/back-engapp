<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Word;
use Carbon\CarbonImmutable;
use Database\Seeders\StarterWordSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LearnWordTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_learning_preserves_history_and_schedules_the_first_review_once(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-09T10:00:00Z'));
        $this->seed(StarterWordSeeder::class);
        $word = Word::where('english', 'house')->sole();
        $user = User::factory()->create();
        $progress = $user->wordProgress()->create(['word_id' => $word->id]);

        $packet = $this->actingAs($user)->postJson('/api/study-sessions', ['mode' => 'en'])->assertCreated()->json();
        $this->travel(1)->minute();
        $shownAt = now()->toISOString();
        $this->postJson("/api/study-sessions/{$packet['id']}/completion", [
            'reason' => 'completed',
            'presentations' => [[
                'card_id' => $packet['cards'][0]['id'],
                'shown_at' => $shownAt,
                'answer' => ['option_id' => $packet['cards'][0]['answer_id'], 'at' => $shownAt],
            ]],
        ])->assertOk()->assertJsonPath('shown', 1)->assertJsonPath('correct', 1);

        $session = $user->studySessions()->findOrFail($packet['id']);
        $history = $session->history;
        $activity = $progress->fresh()->only(['shown_count', 'last_shown_at', 'answers']);

        $this->travel(1)->minute();
        $markedAt = now()->toImmutable();
        $url = "/api/study-words/{$word->id}/learn";
        $response = $this->postJson($url)->assertOk()->assertExactJson([
            'word_id' => $word->id, 'status' => 'learned', 'new_count' => 19, 'active_count' => 0, 'learned_count' => 1,
        ]);
        $progress->refresh();
        $this->assertTrue($progress->learned_at->equalTo($markedAt));
        $this->assertTrue($progress->status_changed_at->equalTo($markedAt));
        $this->assertTrue($progress->next_review_at->equalTo($markedAt->addDays(config('study.review_intervals.0'))));
        $this->assertSame(0, $progress->review_step);
        $this->assertEquals($activity, $progress->only(array_keys($activity)));
        $this->assertSame($history, $session->fresh()->history);
        $this->getJson('/api/words?status=learning')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/words?status=learned')->assertOk()->assertJsonPath('data.0.id', $word->id);
        $levelIndex = array_search($word->level, Word::LEVELS, true);
        $this->assertIsInt($levelIndex);
        $this->getJson('/api/study-words')->assertOk()->assertJsonPath("level_counts.$levelIndex.learned_count", 1);
        $this->getJson('/api/study-statistics?status=learned')->assertOk()->assertJsonPath('words.data.0.shown_count', 1);

        $saved = $progress->getAttributes();
        $this->travel(1)->day();
        $this->postJson($url)->assertOk()->assertExactJson($response->json());
        $this->assertSame($saved, $progress->fresh()->getAttributes());

        $this->postJson("/api/study-words/{$word->id}/relearn")->assertOk()
            ->assertJsonPath('status', 'learning')->assertJsonPath('active_count', 1)->assertJsonPath('learned_count', 0);
        $progress->refresh();
        $this->assertNull($progress->learned_at);
        $this->assertNull($progress->next_review_at);
        $this->assertEquals($activity, $progress->only(array_keys($activity)));
        $this->assertSame($history, $session->fresh()->history);
    }

    public function test_an_unseen_personal_card_can_be_learned_and_stays_out_of_statistics(): void
    {
        $user = User::factory()->create();
        $wordId = $this->actingAs($user)->postJson('/api/personal-words', [
            'english' => 'take it easy', 'russian' => 'не напрягайся',
        ])->assertOk()->assertJsonPath('word.status', 'new')->json('word.id');

        $this->postJson("/api/study-words/$wordId/learn")->assertNotFound();
        $this->postJson('/api/study-words', ['word_ids' => [$wordId]])->assertOk();
        $this->postJson("/api/study-words/$wordId/learn")->assertOk()
            ->assertJsonPath('status', 'learned')->assertJsonPath('learned_count', 1);
        $progress = $user->wordProgress()->where('word_id', $wordId)->sole();
        $this->assertSame(0, $progress->shown_count);
        $this->assertNull($progress->last_shown_at);
        $this->assertSame(0, $user->studySessions()->count());
        $this->getJson('/api/study-statistics?status=learned')->assertOk()
            ->assertJsonPath('words.total', 0)->assertJsonPath('summary.words', 0)->assertJsonPath('dynamics.days', []);
    }

    public function test_learning_requires_progress_owned_by_the_current_user_for_a_visible_card(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $shared = Word::create(['english' => 'table', 'russian' => 'стол']);
        $otherProgress = $other->wordProgress()->create(['word_id' => $shared->id]);
        $private = new Word(['english' => 'take it easy', 'russian' => 'не напрягайся']);
        $private->forceFill(['owner_id' => $other->id])->save();
        $user->wordProgress()->create(['word_id' => $private->id]);
        $deleted = Word::create(['english' => 'chair', 'russian' => 'стул']);
        $user->wordProgress()->create(['word_id' => $deleted->id]);
        $deleted->delete();

        $this->postJson("/api/study-words/{$shared->id}/learn")->assertUnauthorized();
        $this->actingAs($user);
        foreach ([$shared->id, $private->id, $deleted->id] as $wordId) {
            $this->postJson("/api/study-words/$wordId/learn")->assertNotFound();
        }

        $this->assertSame(2, $user->wordProgress()->count());
        $this->assertSame(0, $user->wordProgress()->whereNotNull('learned_at')->count());
        $this->assertNull($otherProgress->fresh()->learned_at);
    }
}
