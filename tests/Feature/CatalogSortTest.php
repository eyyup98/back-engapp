<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Word;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogSortTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_orders_each_field_in_both_directions_with_stable_ties(): void
    {
        $user = User::factory()->create();
        $plum = $user->personalWords()->create(['english' => 'plum', 'russian' => 'слива', 'level' => 'A0'])->id;
        $pear = Word::create(['english' => 'pear', 'russian' => 'груша', 'level' => 'C2'])->id;
        $mint = Word::create(['english' => 'mint', 'russian' => 'мята', 'level' => 'B2'])->id;
        $pearTree = Word::create(['english' => 'Pear', 'russian' => 'грушевое дерево', 'level' => 'A1'])->id;
        $lemon = Word::create(['english' => 'lemon', 'russian' => 'лимон', 'level' => 'C1'])->id;
        $apple = Word::create(['english' => 'apple', 'russian' => 'яблоко', 'level' => 'B1'])->id;
        $berry = Word::create(['english' => 'berry', 'russian' => 'ягода', 'level' => 'A2'])->id;
        $banana = Word::create(['english' => 'banana', 'russian' => 'банан', 'level' => 'A0'])->id;
        $salad = $user->personalWords()->create(['english' => 'salad', 'russian' => 'салат'])->id;

        foreach ([$pearTree, $lemon] as $id) {
            $user->wordProgress()->create(['word_id' => $id]);
        }
        foreach ([$pear, $apple, $salad] as $id) {
            $user->wordProgress()->create(['word_id' => $id])->forceFill(['learned_at' => now()])->save();
        }

        $expected = [
            'english' => [
                'asc' => [$apple, $banana, $berry, $lemon, $mint, $pear, $pearTree, $plum, $salad],
                'desc' => [$salad, $plum, $pear, $pearTree, $mint, $lemon, $berry, $banana, $apple],
            ],
            'status' => [
                'asc' => [$plum, $mint, $berry, $banana, $pearTree, $lemon, $pear, $apple, $salad],
                'desc' => [$pear, $apple, $salad, $pearTree, $lemon, $plum, $mint, $berry, $banana],
            ],
            'section' => [
                'asc' => [$banana, $pearTree, $berry, $apple, $mint, $lemon, $pear, $plum, $salad],
                'desc' => [$plum, $salad, $pear, $lemon, $mint, $apple, $berry, $pearTree, $banana],
            ],
            'id' => [
                'asc' => [$plum, $pear, $mint, $pearTree, $lemon, $apple, $berry, $banana, $salad],
                'desc' => [$salad, $banana, $berry, $apple, $lemon, $pearTree, $mint, $pear, $plum],
            ],
        ];

        $this->actingAs($user);
        foreach ($expected as $sort => $directions) {
            foreach ($directions as $direction => $ids) {
                $this->getJson("/api/words?sort={$sort}&direction={$direction}")->assertOk()
                    ->assertJsonPath('data.*.id', $ids);
            }
        }

        $this->getJson('/api/words?sort=english')->assertOk()->assertJsonPath('data.*.id', $expected['english']['asc']);
        $this->getJson('/api/words?sort=unknown&direction=reverse')->assertUnprocessable()
            ->assertJsonValidationErrors(['sort', 'direction']);
    }

    public function test_catalog_sorts_the_full_filtered_result_before_pagination(): void
    {
        [$user, $other] = User::factory()->count(2)->create();
        $ids = [];
        foreach (range(1, 35) as $index) {
            $ids[] = $user->personalWords()->create(['english' => "item {$index}", 'russian' => 'слово'])->id;
        }
        $itemInStudy = $user->personalWords()->create(['english' => 'item in study', 'russian' => 'в изучении']);
        $user->wordProgress()->create(['word_id' => $itemInStudy->id]);
        $user->personalWords()->create(['english' => 'outside search', 'russian' => 'другое слово']);
        $other->personalWords()->create(['english' => 'item from another user', 'russian' => 'чужое слово']);
        Word::create(['english' => 'shared item', 'russian' => 'общее слово', 'level' => 'A0']);

        $ids = array_reverse($ids);
        $query = ['source' => 'mine', 'status' => 'new', 'search' => 'item', 'sort' => 'id', 'direction' => 'desc'];
        $response = $this->actingAs($user)->getJson('/api/words?'.http_build_query($query))->assertOk()
            ->assertJsonPath('total', 35)->assertJsonPath('current_page', 1)->assertJsonPath('data.*.id', array_slice($ids, 0, 30));

        $next = $response->json('next_page_url');
        parse_str(parse_url($next, PHP_URL_QUERY), $params);
        $this->assertEquals($query + ['page' => '2'], $params);
        $this->getJson($next)->assertOk()->assertJsonPath('current_page', 2)
            ->assertJsonPath('data.*.id', array_slice($ids, 30));
    }
}
