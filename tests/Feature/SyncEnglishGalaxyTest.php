<?php

namespace Tests\Feature;

use App\EnglishGalaxy\DictionaryClient;
use App\EnglishGalaxy\DictionaryExport;
use App\EnglishGalaxy\WordImporter;
use App\Models\User;
use App\Models\Word;
use Database\Seeders\StarterWordSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SyncEnglishGalaxyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    public function test_export_fetches_all_pages_and_writes_only_dictionary_data(): void
    {
        $user = User::factory()->create();
        $pages = [];
        Http::fake([DictionaryClient::URL => function (Request $request) use (&$pages) {
            $page = $request['page'];
            $pages[] = $page;
            $this->assertSame('POST', $request->method());
            $this->assertSame(['count' => 100, 'native' => 'ru', 'target' => 'en', 'page' => $page, 'sort' => 'alpha'], $request->data());
            $this->assertSame(['*/*'], $request->header('Accept'));
            $this->assertSame(['application/json'], $request->header('Content-Type'));
            $this->assertSame(['keep-alive'], $request->header('Connection'));
            $this->assertSame(['ru-DE;q=1.0, de-DE;q=0.9, en-DE;q=0.8'], $request->header('Accept-Language'));
            $this->assertSame(['br;q=1.0, gzip;q=0.9, deflate;q=0.8'], $request->header('Accept-Encoding'));
            $this->assertSame([DictionaryClient::USER_AGENT], $request->header('User-Agent'));
            $this->assertSame(['Bearer test-session-token'], $request->header('Authorization'));

            $words = array_map(fn (int $id): array => $this->word($id, "phrase {$id}", "перевод {$id}") + ['unrelated' => 'ignored'],
                range(($page - 1) * 100 + 1, min($page * 100, 718)));
            if ($page === 1) {
                $words[0] = $this->word(28582, 'a lot', 'много', [
                    'transcription' => '[eɪ lɒt]',
                    'translations' => ['много', 'немало, порядком'],
                    'audio' => [['accent' => 'en-am', 'gender' => 'male', 'url' => 'https://example.test/1.mp3', 'extra' => 'ignored']],
                ]);
            }

            return Http::response($this->page($words, $page, 8, 718) + ['unrelated' => 'test-session-token']);
        }]);

        $this->sync(['--user' => $user->id])
            ->expectsOutput('Уникальных записей: 718. Избранных: 58.')
            ->expectsOutput("План импорта для пользователя {$user->id}. Новых личных карточек и связей: 718.")
            ->assertSuccessful();
        $this->assertSame(range(1, 8), $pages);
        Http::assertSentCount(8);
        $this->assertDatabaseCount(WordImporter::TABLE, 0);
        $this->assertDatabaseCount('words', 0);
        $this->assertDatabaseCount('user_word_progress', 0);

        $disk = Storage::disk('local');
        $files = $disk->allFiles('english-galaxy');
        $this->assertCount(3, $files);
        $directory = dirname($files[0]);
        $stream = $disk->readStream("{$directory}/words.csv");
        try {
            $this->assertSame(['english_galaxy_id', 'english', 'russian', 'ipa', 'translations', 'isFavorite', 'studyProgress', 'repeated'],
                fgetcsv($stream, escape: ''));
            $this->assertSame(['28582', 'a lot', 'много', '[eɪ lɒt]', '["много","немало, порядком"]', '1', '1', '5'],
                fgetcsv($stream, escape: ''));
            $count = 1;
            while (fgetcsv($stream, escape: '') !== false) {
                $count++;
            }
            $this->assertSame(718, $count);
        } finally {
            fclose($stream);
        }
        $audio = $disk->json("{$directory}/audio.json");
        $this->assertCount(718, $audio);
        $this->assertSame(['id' => 28582, 'word' => 'a lot', 'audio' => [
            ['url' => 'https://example.test/1.mp3', 'accent' => 'en-am', 'gender' => 'male'],
        ]], $audio[0]);
        $this->assertCount(58, $disk->json("{$directory}/favorite-audio.json"));
        foreach ($files as $file) {
            $this->assertStringNotContainsString('test-session-token', $disk->get($file));
            $this->assertSame('private', $disk->getVisibility($file));
        }
    }

    #[DataProvider('brokenPages')]
    public function test_page_failure_stops_before_writing_files_or_words(int $status, array $pagination, array $ids, string $message): void
    {
        $user = User::factory()->create();
        $words = array_map(fn (int $id): array => $this->word($id), $ids);
        Http::fakeSequence(DictionaryClient::URL)
            ->push($this->page([$this->word(1)], 1, 2, 3))
            ->push(['pagination' => $pagination, 'words' => $words, 'message' => 'test-session-token'], $status);

        $this->sync(['--user' => $user->id, '--apply' => true])->expectsOutput($message)->assertFailed();
        Http::assertSentCount(2);
        $this->assertDatabaseCount('words', 0);
        $this->assertDatabaseCount('user_word_progress', 0);
        $this->assertDatabaseCount(WordImporter::TABLE, 0);
        $this->assertSame([], Storage::disk('local')->allFiles('english-galaxy'));
    }

    public static function brokenPages(): array
    {
        $expected = ['total' => 3, 'currentPage' => 2, 'lastPage' => 2];

        return [
            'unauthorized' => [401, [], [], 'English Galaxy, страница 2: HTTP 401.'],
            'forbidden' => [403, [], [], 'English Galaxy, страница 2: HTTP 403.'],
            'rate limit' => [429, [], [], 'English Galaxy, страница 2: HTTP 429.'],
            'wrong page' => [200, ['currentPage' => 1] + $expected, [2, 3], 'English Galaxy, страница 2: некорректная или изменившаяся пагинация.'],
            'changed total' => [200, ['total' => 4] + $expected, [2, 3], 'English Galaxy, страница 2: некорректная или изменившаяся пагинация.'],
            'changed last page' => [200, ['lastPage' => 3] + $expected, [2, 3], 'English Galaxy, страница 2: некорректная или изменившаяся пагинация.'],
            'duplicate ID' => [200, $expected, [2, 1], 'English Galaxy, страница 2: повторяется ID 1.'],
            'missing records' => [200, $expected, [2], 'English Galaxy: неполная выборка. Ожидалось 3 карточек, получено 2.'],
        ];
    }

    public function test_apply_adds_personal_cards_to_the_new_catalog_and_preserves_a_learned_card_on_sync(): void
    {
        [$user, $other] = User::factory()->count(2)->create();
        $this->seed(StarterWordSeeder::class);
        $shared = Word::shared()->where('english', 'table')->sole();
        foreach (range(1, 31) as $index) {
            Word::create(['english' => "table {$index}", 'russian' => "значение {$index}", 'frequency_rank' => $index]);
        }
        $other->personalWords()->create(['english' => 'absent', 'russian' => 'отсутствующий']);
        $initial = [$this->word(26410, 'table', 'стол', ['transcription' => '[ˈteɪbl]'])];
        $later = [
            $this->word(26410, 'table', 'таблица'), $this->word(29870, 'absent', 'отсутствующий'),
        ];
        Http::fakeSequence(DictionaryClient::URL)
            ->push($this->page($initial))->push($this->page($later))->push($this->page($later))->push($this->page($later));

        $this->sync(['--user' => $user->id, '--apply' => true])
            ->expectsOutput("Импорт для пользователя {$user->id}. Новых личных карточек и связей: 1.")
            ->assertSuccessful();
        $private = $user->personalWords()->sole();
        $this->assertDatabaseHas(WordImporter::TABLE, ['user_id' => $user->id, 'word_id' => $private->id, 'english_galaxy_id' => 26410]);
        $this->assertDatabaseCount('user_word_progress', 0);

        $this->actingAs($user)->getJson('/api/words?search=table&status=new')->assertOk()->assertJsonPath('total', 33)
            ->assertJsonPath('data.0.id', $shared->id)->assertJsonPath('data.0.level', 'A0')
            ->assertJsonPath('data.1.id', $private->id)->assertJsonPath('data.1.ipa', '[ˈteɪbl]')->assertJsonPath('data.1.is_personal', true);
        $this->getJson('/api/words?source=mine&search=table&status=new')->assertOk()
            ->assertJsonPath('data.0.id', $private->id)->assertJsonPath('data.0.is_added', false);

        $this->postJson('/api/study-words', ['word_ids' => [$private->id]])
            ->assertOk()->assertJsonPath('added_word_ids', [$private->id]);
        $session = $this->postJson('/api/study-sessions', ['mode' => 'en'])->assertCreated()->json();
        $this->assertSame($private->id, $session['cards'][0]['word']['id']);
        $now = now()->toIso8601String();
        $this->postJson("/api/study-sessions/{$session['id']}/completion", [
            'reason' => 'completed',
            'presentations' => [[
                'card_id' => $session['cards'][0]['id'], 'shown_at' => $now,
                'answer' => ['option_id' => $private->id, 'at' => $now],
                'action' => ['type' => 'learned', 'at' => $now],
            ]],
        ])->assertOk()->assertJsonPath('learned', 1);
        $this->patchJson("/api/personal-words/{$private->id}", ['russian' => 'обеденный стол', 'ipa' => '[teɪbl]'])
            ->assertOk()->assertJsonPath('word.status', 'learned');
        $before = $user->wordProgress()->sole()->getRawOriginal();
        $history = $user->studySessions()->sole()->getRawOriginal();

        $this->sync(['--user' => $user->id])
            ->expectsOutput("План импорта для пользователя {$user->id}. Новых личных карточек и связей: 1.")
            ->assertSuccessful();
        $this->assertDatabaseCount(WordImporter::TABLE, 1);

        $this->sync(['--user' => $user->id, '--apply' => true])
            ->expectsOutput("Импорт для пользователя {$user->id}. Новых личных карточек и связей: 1.")
            ->assertSuccessful();
        $this->sync(['--user' => $user->id, '--apply' => true])
            ->expectsOutput("Импорт для пользователя {$user->id}. Новых личных карточек и связей: 0.")
            ->assertSuccessful();

        $links = DB::table(WordImporter::TABLE)->where('user_id', $user->id)->pluck('word_id', 'english_galaxy_id');
        $this->assertCount(2, $links);
        $this->assertSame($private->id, $links[26410]);
        $this->assertEquals($before, $user->wordProgress()->sole()->getRawOriginal());
        $this->assertEquals($history, $user->studySessions()->sole()->getRawOriginal());
        $this->getJson('/api/words?source=mine&search=table&status=learned')->assertOk()->assertJsonPath('data.0.id', $private->id)
            ->assertJsonPath('data.0.russian', 'обеденный стол')->assertJsonPath('data.0.ipa', '[teɪbl]');
        $this->getJson('/api/words?source=mine&status=new')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $links[29870]);
        $this->assertSame(0, $other->wordProgress()->count());
    }

    public function test_saved_export_attaches_private_local_pronunciation_to_the_offline_packet(): void
    {
        [$owner, $other] = User::factory()->count(2)->create();
        $this->seed(StarterWordSeeder::class);
        $export = app(DictionaryExport::class)->save([$this->word(26410, 'table', 'стол', [
            'audio' => [
                ['accent' => 'en-am', 'url' => 'https://example.test/us.mp3'],
                ['accent' => 'en-br', 'url' => 'https://example.test/gb.mp3'],
                ['url' => 'https://example.test/let´s.mp3'],
            ],
        ])]);
        $disk = Storage::disk('local');
        $disk->put('mp3/26410-table-en-US.mp3', 'US recording');
        $disk->put('mp3/26410-table-en-GB.mp3', 'UK recording');
        $options = ['--user' => $owner->id, '--apply' => true, '--from-export' => $disk->path($export), '--audio-dir' => $disk->path('mp3')];

        $this->artisan('english-galaxy:sync', $options)
            ->expectsOutput('English Galaxy ID 26410: отсутствуют MP3 (unknown).')->assertFailed();
        $this->assertSame(0, $owner->personalWords()->count());
        $this->assertDatabaseCount(WordImporter::TABLE, 0);
        $disk->put('mp3/26410-table-unknown.mp3', 'unlabelled recording');
        $this->artisan('english-galaxy:sync', $options)->assertSuccessful();
        $this->artisan('english-galaxy:sync', $options)->expectsOutput("Импорт для пользователя {$owner->id}. Новых личных карточек и связей: 0.")
            ->assertSuccessful();
        Http::assertNothingSent();

        $word = $owner->personalWords()->sole();
        $this->assertCount(3, $disk->allFiles('english-galaxy-recordings'));
        $this->assertSame('https://example.test/gb.mp3', $word->audio['en-GB']['source']);
        $this->actingAs($owner)->postJson('/api/study-words', ['word_ids' => [$word->id]])->assertOk();
        $url = $this->postJson('/api/study-sessions', ['mode' => 'en'])->assertCreated()
            ->assertJsonPath('cards.0.word.audio.unknown.source', 'https://example.test/let´s.mp3')->json('cards.0.word.audio.en-GB.url');
        $this->assertStringStartsWith('/api/personal-word-audio/', $url);
        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'audio/mpeg');
        $this->assertSame('UK recording', $response->baseResponse->getFile()->getContent());
        $this->actingAs($other)->getJson($url)->assertNotFound();
        auth()->logout();
        $this->getJson($url)->assertUnauthorized();
    }

    public function test_apply_keeps_a_manual_pair_when_a_new_external_id_would_conflict(): void
    {
        $user = User::factory()->create();
        $manual = $user->personalWords()->create(['english' => 'table', 'russian' => 'стол', 'ipa' => '[teɪbl]']);
        Http::fake([DictionaryClient::URL => Http::response($this->page([$this->word(26410, 'table', 'стол')]))]);

        $this->sync(['--user' => $user->id, '--apply' => true])
            ->expectsOutput('English Galaxy ID 26410 совпадает с другой личной карточкой.')->assertFailed();
        $this->assertDatabaseCount(WordImporter::TABLE, 0);
        $this->assertSame($manual->id, $user->personalWords()->sole()->id);
        $this->assertSame('[teɪbl]', $manual->fresh()->ipa);
    }

    public function test_apply_rolls_back_the_batch_if_a_write_fails(): void
    {
        $user = User::factory()->create();
        Http::fake([DictionaryClient::URL => Http::response($this->page([$this->word(1), $this->word(2, 'stop')]))]);
        Word::creating(function (Word $word): void {
            if ($word->english === 'stop') {
                throw new RuntimeException('Имитация сбоя записи.');
            }
        });

        $this->sync(['--user' => $user->id, '--apply' => true])->expectsOutput('Имитация сбоя записи.')->assertFailed();
        $this->assertDatabaseCount('words', 0);
        $this->assertDatabaseCount('user_word_progress', 0);
        $this->assertDatabaseCount(WordImporter::TABLE, 0);
    }

    public function test_apply_requires_an_explicit_destination(): void
    {
        Http::fake();
        $this->artisan('english-galaxy:sync', ['--apply' => true])
            ->expectsOutput('Укажите числовой ID пользователя EngApp через --user.')->assertFailed();
        Http::assertNothingSent();
    }

    private function sync(array $arguments): PendingCommand
    {
        return $this->artisan('english-galaxy:sync', $arguments)
            ->expectsQuestion('Токен сессии English Galaxy', 'test-session-token');
    }

    private function page(array $words, int $page = 1, int $last = 1, ?int $total = null): array
    {
        return ['pagination' => ['total' => $total ?? count($words), 'currentPage' => $page, 'lastPage' => $last], 'words' => $words];
    }

    private function word(int $id, string $english = 'take it easy', string $russian = 'не напрягайся', array $overrides = []): array
    {
        return $overrides + [
            'id' => $id, 'word' => $english, 'translation' => $russian, 'transcription' => null,
            'translations' => [$russian], 'isFavorite' => (int) ($id <= 58 || $id === 28582),
            'studyProgress' => 1, 'repeated' => 5, 'audio' => [],
        ];
    }
}
