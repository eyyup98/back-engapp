<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Word;
use App\Study\Spelling;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudyStatisticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_local_cutoff_uses_shown_at_and_keeps_all_time_dates(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10T05:00:00Z'));
        $user = User::factory()->create();
        $twice = $this->addWord($user, 'table');
        $before = $this->addWord($user, 'chair');
        $unseen = $this->addWord($user, 'floor');
        Word::create(['english' => 'ceiling', 'russian' => 'потолок']);
        $user->studySessions()->create(['mode' => 'ru', 'cards' => [$this->event($unseen, '2026-12-07T08:00:00Z')['card']]]);

        $boundary = '2026-12-06T19:00:00Z';
        [$session, $body] = $this->complete($user, [$this->event($twice, $boundary, ['answer' => ['option_id' => $twice->id, 'at' => $boundary]])]);
        $this->complete($user, [
            $this->event($twice, '2026-12-02T04:00:00Z', [], ['kind' => 'review']),
            $this->event($before, '2026-12-06T18:59:59Z'),
        ]);
        $this->postJson("/api/study-sessions/$session/completion", $body)->assertOk()->assertJsonPath('shown', 1);

        $this->getJson('/api/study-statistics?timezone=Asia%2FAshgabat')->assertOk()
            ->assertJsonPath('words.total', 2)->assertJsonPath('words.data.1.shown_count', 2)
            ->assertJsonPath('dynamics.days.0.date', '2026-12-02');
        $this->getJson('/api/study-statistics?timezone=Asia%2FAshgabat&from=2026-12-07')->assertOk()
            ->assertJsonPath('timezone', 'Asia/Ashgabat')
            ->assertJsonCount(1, 'words.data')->assertJsonPath('words.data.0.id', $twice->id)
            ->assertJsonPath('words.data.0.shown_count', 1)
            ->assertJsonPath('words.data.0.first_shown_at', '2026-12-02T04:00:00.000000Z')
            ->assertJsonPath('words.data.0.last_shown_at', '2026-12-06T19:00:00.000000Z')
            ->assertJsonPath('words.data.0.last_review_at', '2026-12-02T04:00:00.000000Z')
            ->assertJsonPath('words.data.0.days_since_last_shown', 3)
            ->assertJsonPath('summary.words', 1)->assertJsonPath('summary.learning', 1)
            ->assertJsonPath('dynamics.days', [['date' => '2026-12-07', 'words' => 1, 'shown' => 1, 'first_shown' => 0, 'learned' => 0, 'correct' => 1, 'incorrect' => 0]]);
    }

    public function test_outcomes_current_status_and_filters_are_shared_by_all_parts_of_the_report(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11T05:00:00Z'));
        $user = User::factory()->create();
        $personal = $this->addWord($user, 'breathe', personal: true);
        $shared = $this->addWord($user, 'breathe');
        $this->complete($user, [$this->event($personal, '2026-12-06T18:59:58Z', [
            'action' => ['type' => 'learned', 'at' => '2026-12-06T19:00:01Z'],
        ])]);

        $spelling = Spelling::make($personal->english);
        $tiles = range(1, count($spelling['tiles']));
        $wrong = $tiles;
        [$wrong[0], $wrong[1]] = [$wrong[1], $wrong[0]];
        $this->complete($user, [
            $this->event($personal, '2026-12-07T00:00:00Z', [
                'answer' => ['tile_ids' => $wrong, 'at' => '2026-12-07T00:00:01Z'],
                'confirmed_at' => '2026-12-07T00:00:02Z', 'corrected_tiles' => $tiles,
            ], ['kind' => 'review', 'spelling' => $spelling]),
            $this->event($personal, '2026-12-07T01:00:00Z', [
                'revealed_at' => '2026-12-07T01:00:01Z',
                'answer' => ['option_id' => $personal->id, 'at' => '2026-12-07T01:00:02Z'],
            ]),
            $this->event($personal, '2026-12-07T02:00:00Z', [
                'answer' => ['option_id' => $personal->id, 'at' => '2026-12-07T02:00:00Z'],
            ]),
            $this->event($shared, '2026-12-07T03:00:00Z'),
            $this->event($personal, '2026-12-08T09:00:00Z', ['revealed_at' => '2026-12-08T09:00:01Z'], ['kind' => 'review']),
        ]);

        $query = '/api/study-statistics?timezone=Asia%2FAshgabat&from=2026-12-07';
        $this->getJson($query)->assertOk()->assertJsonPath('words.total', 2)
            ->assertJsonPath('words.data.0.id', $personal->id)->assertJsonPath('words.data.1.id', $shared->id)
            ->assertJsonPath('words.data.1.accuracy_percent', null)
            ->assertJsonPath('summary.words', 2)->assertJsonPath('summary.learned', 1)->assertJsonPath('summary.due', 1)
            ->assertJsonPath('dynamics.weeks.0.words', 2);

        $filtered = $this->getJson($query.'&section=mine&status=learned')->assertOk()
            ->assertJsonPath('words.total', 1)->assertJsonPath('summary.learning', 0)
            ->assertJsonPath('summary.sections.0.section', 'mine')
            ->assertJsonPath('dynamics.days.0.learned', 1)->assertJsonPath('dynamics.days.0.first_shown', 0)
            ->assertJsonPath('dynamics.weeks.0.words', 1)->assertJsonPath('dynamics.weeks.0.correct', 2)
            ->assertJsonPath('dynamics.weeks.0.incorrect', 1);
        $row = $filtered->json('words.data.0');
        $this->assertEquals([
            'shown_count' => 4, 'correct_count' => 1, 'incorrect_count' => 1, 'corrected_count' => 1,
            'hinted_count' => 1, 'unanswered_count' => 1, 'revealed_count' => 2, 'answer_count' => 3,
            'accuracy_percent' => 33.3, 'last_review_at' => '2026-12-08T09:00:00.000000Z',
            'last_review_error_at' => '2026-12-07T00:00:00.000000Z', 'status' => 'learned',
        ], array_intersect_key($row, array_flip([
            'shown_count', 'correct_count', 'incorrect_count', 'corrected_count', 'hinted_count', 'unanswered_count',
            'revealed_count', 'answer_count', 'accuracy_percent', 'last_review_at', 'last_review_error_at', 'status',
        ])));
        foreach (['errors', 'accuracy', 'reveals', 'review_errors'] as $rank) {
            $filtered->assertJsonCount(1, "difficult.$rank")->assertJsonPath("difficult.$rank.0.id", $personal->id);
        }
        $this->getJson($query.'&section=A0&status=learning')->assertOk()
            ->assertJsonPath('words.data.0.id', $shared->id)->assertJsonPath('summary.learned', 0)
            ->assertJsonPath('dynamics.weeks.0.shown', 1)->assertJsonCount(0, 'difficult.errors');
    }

    public function test_all_sort_directions_use_the_filtered_list_before_pagination(): void
    {
        $user = User::factory()->create();
        $events = $expected = [];
        for ($index = 0; $index < 34; $index++) {
            $word = $this->addWord($user, $index < 2 ? 'duplicate' : sprintf('word %02d', 40 - $index));
            $shown = 1 + $index % 3;
            $expected[] = ['id' => $word->id, 'english' => $word->english, 'shown_count' => $shown];
            $events[] = $this->event($word, '2026-12-07T00:00:00Z');
            for ($show = 0; $show < $shown; $show++) {
                $events[] = $this->event($word, '2026-12-08T00:00:00Z');
            }
        }
        $this->complete($user, $events);

        foreach (['english', 'id', 'shown_count'] as $sort) {
            foreach (['asc', 'desc'] as $direction) {
                $sorted = $expected;
                usort($sorted, fn (array $a, array $b) => ($direction === 'asc' ? $a[$sort] <=> $b[$sort] : $b[$sort] <=> $a[$sort]) ?: $a['id'] <=> $b['id']);
                $query = "/api/study-statistics?from=2026-12-08&sort=$sort&direction=$direction";
                $first = $this->getJson($query)->assertOk()->assertJsonPath('words.total', 34)->assertJsonPath('summary.words', 34);
                $second = $this->getJson($query.'&page=2')->assertOk()->assertJsonPath('words.current_page', 2);
                $this->assertSame(array_column($sorted, 'id'), [
                    ...array_column($first->json('words.data'), 'id'), ...array_column($second->json('words.data'), 'id'),
                ]);
            }
        }
    }

    public function test_the_report_is_private_and_excludes_archived_cards_with_history(): void
    {
        [$owner, $other] = User::factory()->count(2)->create();
        $firstWord = $this->addWord($owner, 'secret word', personal: true);
        $secondWord = $this->addWord($other, 'other word', personal: true);
        $archived = $this->addWord($owner, 'archived');
        $this->getJson('/api/study-statistics')->assertUnauthorized();
        $this->complete($owner, [$this->event($firstWord, '2026-12-07T03:00:00Z'), $this->event($archived, '2026-12-07T03:00:00Z')]);
        $this->complete($other, [$this->event($secondWord, '2026-12-07T03:00:00Z')]);
        $archived->delete();

        $this->actingAs($owner)->getJson('/api/study-statistics')->assertOk()
            ->assertJsonPath('words.total', 1)->assertJsonPath('words.data.0.id', $firstWord->id);
        $this->actingAs($other)->getJson('/api/study-statistics')->assertOk()
            ->assertJsonPath('words.total', 1)->assertJsonPath('words.data.0.id', $secondWord->id);
        $this->getJson('/api/study-statistics?from=2026-02-30&timezone=invalid&status=new')
            ->assertUnprocessable()->assertJsonValidationErrors(['from', 'timezone', 'status']);
    }

    private function addWord(User $user, string $english, bool $personal = false): Word
    {
        $word = new Word(['english' => $english, 'russian' => 'перевод '.Word::withTrashed()->count(), 'level' => $personal ? null : 'A0']);
        $word->forceFill(['owner_id' => $personal ? $user->id : null])->save();
        $user->wordProgress()->create(['word_id' => $word->id]);

        return $word;
    }

    private function event(Word $word, string $time, array $presentation = [], array $card = []): array
    {
        return [
            'card' => [
                'kind' => 'learning', 'word' => $word->only(['id', 'english']), 'direction' => 'ru_en',
                'options' => [['id' => $word->id]], 'answer_id' => $word->id, ...$card,
            ],
            'presentation' => ['shown_at' => $time, ...$presentation],
        ];
    }

    private function complete(User $user, array $events): array
    {
        $cards = $presentations = [];
        foreach ($events as $index => $event) {
            $cards[] = ['id' => $index + 1, ...$event['card']];
            $presentations[] = ['card_id' => $index + 1, ...$event['presentation']];
        }
        $session = $user->studySessions()->create(['mode' => 'ru', 'cards' => $cards]);
        $body = ['reason' => 'completed', 'presentations' => $presentations];
        $this->actingAs($user)->postJson("/api/study-sessions/$session->id/completion", $body)->assertOk();

        return [$session->id, $body];
    }
}
