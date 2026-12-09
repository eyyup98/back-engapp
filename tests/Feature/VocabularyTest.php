<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Word;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VocabularyTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_status_and_is_added_use_only_the_current_users_progress(): void
    {
        $house = $this->word('house', 'дом', 1);
        $garden = $this->word('garden', 'сад', 2);
        $first = User::factory()->create();
        $second = User::factory()->create();

        $first->wordProgress()->create(['word_id' => $house->id]);
        $second->wordProgress()->create(['word_id' => $house->id])->forceFill(['learned_at' => now()])->save();
        $second->wordProgress()->create(['word_id' => $garden->id]);

        $this->actingAs($first)->getJson('/api/words')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $house->id)
            ->assertJsonPath('data.0.status', 'learning')
            ->assertJsonPath('data.0.is_added', true)
            ->assertJsonPath('data.1.id', $garden->id)
            ->assertJsonPath('data.1.status', 'new')
            ->assertJsonPath('data.1.is_added', false);
        $this->getJson('/api/words?status=new')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $garden->id);

        $this->actingAs($second)->getJson('/api/words')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $house->id)
            ->assertJsonPath('data.0.status', 'learned')
            ->assertJsonPath('data.0.is_added', true);
        $this->getJson('/api/words?status=learning')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $garden->id)
            ->assertJsonPath('data.0.status', 'learning')
            ->assertJsonPath('data.0.is_added', true);
    }

    public function test_status_search_and_level_filter_the_whole_catalog_before_pagination(): void
    {
        for ($rank = 1; $rank <= 30; $rank++) {
            $this->word("home fixture $rank", "дом $rank", $rank);
        }

        $wrongLevel = $this->word('hut', 'маленький дом', 31, 'A2');
        $wrongSearch = $this->word('water', 'вода', 32);
        $cottage = $this->word('cottage', 'загородный дом', 33);
        $user = User::factory()->create();

        foreach ([$wrongLevel, $wrongSearch, $cottage] as $learned) {
            $user->wordProgress()->create(['word_id' => $learned->id])->forceFill(['learned_at' => now()])->save();
        }

        $search = rawurlencode('дом');
        $response = $this->actingAs($user)->getJson("/api/words?status=learned&level=A1&search=$search")
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('current_page', 1)
            ->assertJsonPath('last_page', 1)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $cottage->id)
            ->assertJsonPath('data.0.status', 'learned')
            ->assertJsonPath('data.0.is_added', true);

        parse_str(parse_url($response->json('first_page_url'), PHP_URL_QUERY), $pageQuery);
        $this->assertEquals(['level' => 'A1', 'search' => 'дом', 'status' => 'learned', 'page' => '1'], $pageQuery);
    }

    public function test_unsupported_catalog_status_is_rejected(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/words?status=unknown')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_progress_counts_cover_all_levels_and_follow_the_current_users_status_changes(): void
    {
        $house = $this->word('house', 'дом', 1, 'A0');
        $garden = $this->word('garden', 'сад', 2, 'A0');
        $window = $this->word('window', 'окно', 3);
        $rue = $this->word('rue', 'сожалеть', 4, 'C2');
        $user = User::factory()->create();
        $other = User::factory()->create();
        $user->wordProgress()->create(['word_id' => $house->id])->forceFill(['learned_at' => now()])->save();
        $user->wordProgress()->create(['word_id' => $garden->id]);
        $user->wordProgress()->create(['word_id' => $window->id])->forceFill(['learned_at' => now()])->save();
        $other->wordProgress()->create(['word_id' => $rue->id])->forceFill(['learned_at' => now()])->save();

        $expected = [
            ['level' => 'A0', 'total_count' => 2, 'new_count' => 0, 'active_count' => 1, 'learned_count' => 1],
            ['level' => 'A1', 'total_count' => 1, 'new_count' => 0, 'active_count' => 0, 'learned_count' => 1],
            ['level' => 'A2', 'total_count' => 0, 'new_count' => 0, 'active_count' => 0, 'learned_count' => 0],
            ['level' => 'B1', 'total_count' => 0, 'new_count' => 0, 'active_count' => 0, 'learned_count' => 0],
            ['level' => 'B2', 'total_count' => 0, 'new_count' => 0, 'active_count' => 0, 'learned_count' => 0],
            ['level' => 'C1', 'total_count' => 0, 'new_count' => 0, 'active_count' => 0, 'learned_count' => 0],
            ['level' => 'C2', 'total_count' => 1, 'new_count' => 1, 'active_count' => 0, 'learned_count' => 0],
        ];
        $this->actingAs($user)->getJson('/api/study-words?page=2&level=C2&status=new&search=absent')
            ->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('new_count', 1)
            ->assertJsonPath('active_count', 1)
            ->assertJsonPath('learned_count', 2)
            ->assertJsonPath('level_counts', $expected);

        $this->postJson("/api/study-words/{$house->id}/relearn")->assertOk();
        $expected[0]['active_count'] = 2;
        $expected[0]['learned_count'] = 0;
        $this->getJson('/api/study-words')
            ->assertOk()->assertJsonPath('active_count', 2)->assertJsonPath('learned_count', 1)
            ->assertJsonPath('level_counts', $expected);

        $this->postJson('/api/study-words', ['word_ids' => [$rue->id]])->assertOk()
            ->assertJsonPath('new_count', 0)->assertJsonPath('active_count', 3)->assertJsonPath('learned_count', 1);
        $expected[6]['new_count'] = 0;
        $expected[6]['active_count'] = 1;
        $this->getJson('/api/study-words')->assertOk()->assertJsonPath('level_counts', $expected);

        $this->postJson("/api/study-words/{$rue->id}/learn")->assertOk()
            ->assertJsonPath('new_count', 0)->assertJsonPath('active_count', 2)->assertJsonPath('learned_count', 2);
        $expected[6]['active_count'] = 0;
        $expected[6]['learned_count'] = 1;
        $this->getJson('/api/study-words')->assertOk()->assertJsonPath('level_counts', $expected);

        $this->actingAs($other)->getJson('/api/study-words')
            ->assertOk()->assertJsonPath('new_count', 3)->assertJsonPath('active_count', 0)->assertJsonPath('learned_count', 1)
            ->assertJsonPath('level_counts.1.learned_count', 0)
            ->assertJsonPath('level_counts.6.learned_count', 1);
    }

    private function word(string $english, string $russian, int $rank, string $level = 'A1'): Word
    {
        return Word::create([
            'english' => $english,
            'russian' => $russian,
            'ipa' => '/ˈwɜːd/',
            'level' => $level,
            'frequency_rank' => $rank,
            'part_of_speech' => 'noun',
        ]);
    }
}
