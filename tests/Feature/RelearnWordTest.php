<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Word;
use Carbon\CarbonImmutable;
use Database\Seeders\StarterWordSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RelearnWordTest extends TestCase
{
    use RefreshDatabase;

    public function test_relearning_only_changes_the_current_users_word_status_once(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $this->seed(StarterWordSeeder::class);
        $word = Word::where('english', 'house')->sole();
        $foreignWord = Word::where('english', 'water')->sole();
        $user = User::factory()->create();
        $other = User::factory()->create();
        $answers = ['en_ru' => ['correct' => 5, 'incorrect' => 2], 'ru_en' => ['hinted' => 1]];
        $lastShown = now()->subDay();
        $progress = $user->wordProgress()->create(['word_id' => $word->id]);
        $progress->forceFill([
            'shown_count' => 8,
            'last_shown_at' => $lastShown,
            'answers' => $answers,
            'learned_at' => now()->subDays(10),
            'status_changed_at' => now()->subDays(10),
            'next_review_at' => now()->addDays(6),
            'review_step' => 2,
        ])->save();
        $otherProgress = $other->wordProgress()->create(['word_id' => $word->id]);
        $otherProgress->forceFill(['learned_at' => now()->subWeek(), 'next_review_at' => now()->addDay()])->save();
        $otherBefore = $otherProgress->fresh()->getAttributes();
        $other->wordProgress()->create(['word_id' => $foreignWord->id])->forceFill(['learned_at' => now()])->save();

        $this->actingAs($user)->postJson("/api/study-words/{$foreignWord->id}/relearn")->assertNotFound();
        $url = "/api/study-words/{$word->id}/relearn";
        $response = $this->postJson($url)->assertOk()->assertExactJson([
            'word_id' => $word->id,
            'status' => 'learning',
            'new_count' => 19,
            'active_count' => 1,
            'learned_count' => 0,
        ]);

        $progress->refresh();
        $this->assertNull($progress->learned_at);
        $this->assertNull($progress->next_review_at);
        $this->assertSame(0, $progress->review_step);
        $this->assertTrue($progress->status_changed_at->equalTo(now()));
        $this->assertSame(8, $progress->shown_count);
        $this->assertTrue($progress->last_shown_at->equalTo($lastShown));
        $this->assertSame($answers, $progress->answers);
        $this->assertSame($otherBefore, $otherProgress->fresh()->getAttributes());
        $this->assertSame(1, $user->wordProgress()->count());

        $after = $progress->getAttributes();
        $this->travel(1)->minute();
        $this->postJson($url)->assertOk()->assertExactJson($response->json());
        $this->assertSame($after, $progress->fresh()->getAttributes());
    }

    public function test_older_offline_actions_preserve_the_manual_status_and_still_count_answers(): void
    {
        $start = CarbonImmutable::parse('2026-12-04T10:00:00Z');
        $this->travelTo($start);
        $this->seed(StarterWordSeeder::class);
        $word = Word::where('english', 'house')->sole();
        $user = User::factory()->create();
        $progress = $user->wordProgress()->create(['word_id' => $word->id]);
        $this->actingAs($user);

        $offline = $this->postJson('/api/study-sessions', ['mode' => 'mixed'])
            ->assertCreated()->assertJsonCount(2, 'cards')->json();
        $online = $this->postJson('/api/study-sessions', ['mode' => 'en'])->assertCreated()->json();
        $this->travelTo($start->addMinute());
        $at = now()->toISOString();
        $this->postJson("/api/study-sessions/{$online['id']}/completion", [
            'reason' => 'completed',
            'presentations' => [[
                'card_id' => $online['cards'][0]['id'],
                'shown_at' => $at,
                'action' => ['type' => 'learned', 'at' => $at],
            ]],
        ])->assertOk()->assertJsonPath('learned', 1);

        $relearnedAt = $start->addMinutes(2)->addMilliseconds(800);
        $this->travelTo($relearnedAt);
        $this->postJson("/api/study-words/{$word->id}/relearn")->assertOk();
        $first = $offline['cards'][0];
        $second = $offline['cards'][1];
        $this->postJson("/api/study-sessions/{$offline['id']}/completion", [
            'reason' => 'completed',
            'presentations' => [
                [
                    'card_id' => $first['id'],
                    'shown_at' => $relearnedAt->subSeconds(2)->toISOString(),
                    'answer' => [
                        'option_id' => $first['answer_id'],
                        'at' => $relearnedAt->subSecond()->toISOString(),
                    ],
                ],
                [
                    'card_id' => $second['id'],
                    'shown_at' => $relearnedAt->subMilliseconds(700)->toISOString(),
                    'action' => ['type' => 'learned', 'at' => $relearnedAt->subMilliseconds(400)->toISOString()],
                ],
            ],
        ])->assertOk()->assertJsonPath('shown', 2)->assertJsonPath('correct', 1)->assertJsonPath('learned', 0);

        $progress->refresh();
        $this->assertNull($progress->learned_at);
        $this->assertNull($progress->next_review_at);
        $this->assertSame(0, $progress->review_step);
        $this->assertTrue($progress->status_changed_at->equalTo($relearnedAt->startOfSecond()));
        $this->assertSame(3, $progress->shown_count);
        $this->assertSame([$first['direction'] => ['correct' => 1]], $progress->answers);

        $next = $this->postJson('/api/study-sessions', ['mode' => 'en'])
            ->assertCreated()->assertJsonCount(1, 'cards')
            ->assertJsonPath('cards.0.word.id', $word->id)
            ->assertJsonPath('cards.0.kind', 'learning')->json();
        $this->travelTo($relearnedAt->addMinute());
        $at = now()->toISOString();
        $this->postJson("/api/study-sessions/{$next['id']}/completion", [
            'reason' => 'completed',
            'presentations' => [[
                'card_id' => $next['cards'][0]['id'],
                'shown_at' => $at,
                'action' => ['type' => 'learned', 'at' => $at],
            ]],
        ])->assertOk()->assertJsonPath('learned', 1);
        $this->assertNotNull($progress->fresh()->learned_at);
    }
}
