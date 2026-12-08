<?php

namespace Tests\Feature;

use App\EnglishGalaxy\DictionaryClient;
use App\EnglishGalaxy\DictionaryExport;
use App\EnglishGalaxy\Recordings;
use App\Models\User;
use App\Models\Word;
use Database\Seeders\StarterWordSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_export_paginates_and_preserves_every_original_response_body(): void
    {
        $pages = [];
        Http::fake([DictionaryClient::URL => function (Request $request) use (&$pages) {
            $page = $request['page'];
            $this->assertSame('POST', $request->method());
            $this->assertSame(['count' => 100, 'native' => 'ru', 'target' => 'en', 'page' => $page, 'sort' => 'alpha'], $request->data());
            $this->assertSame([DictionaryClient::USER_AGENT], $request->header('User-Agent'));
            $this->assertSame(['Bearer test-session-token'], $request->header('Authorization'));

            $words = array_map(fn (int $id): array => $this->word($id, "phrase {$id}", "перевод {$id}") + ['extra' => ['value' => 'исходное поле']],
                range(($page - 1) * 100 + 1, min($page * 100, 718)));
            if ($page === 1) {
                $words[0] = $this->word(28582, 'a lot', 'много', [
                    'transcription' => '[eɪ lɒt]', 'translations' => ['много', 'немало, порядком'],
                    'level' => 4, 'isFavorite' => 1,
                    'audio' => [['accent' => 'en-am', 'url' => 'https://example.test/1.mp3', 'extra' => 'исходное поле']],
                ]);
            }
            $pages[$page] = json_encode($this->page($words, $page, 8, 718) + ['another_field' => true], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)."\n";

            return Http::response($pages[$page], 200, ['Content-Type' => 'application/json']);
        }]);

        $this->sync()->expectsOutput('Уникальных записей: 718.')->expectsOutput('Новых ID: 718.')->assertSuccessful();
        $this->assertSame(range(1, 8), array_keys($pages));
        Http::assertSentCount(8);
        $this->assertDatabaseCount('words', 0);

        $disk = Storage::disk('local');
        $directory = $disk->directories('english-galaxy/snapshots')[0];
        $this->assertCount(11, $disk->allFiles($directory));
        foreach ($pages as $page => $body) {
            $this->assertSame($body, $disk->get(sprintf('%s/pages/%03d.json', $directory, $page)));
        }
        foreach ($disk->allFiles($directory) as $file) {
            $this->assertStringNotContainsString('test-session-token', $disk->get($file));
            $this->assertSame('private', $disk->getVisibility($file));
        }
        $export = app(DictionaryExport::class);
        $this->assertCount(718, $export->read($disk->path($directory)));
        $this->assertSame(4, $export->levels($disk->path($directory.'/levels.json'))[28582]);
        $this->assertSame('много', $export->read($disk->path($directory))[0]['translation']);
        $disk->assertMissing("{$directory}/favorite-audio.json");
    }

    #[DataProvider('brokenPages')]
    public function test_page_failure_stops_before_writing_files_or_words(int $status, array $pagination, array $ids, string $message): void
    {
        $words = array_map(fn (int $id): array => $this->word($id), $ids);
        Http::fakeSequence(DictionaryClient::URL)
            ->push($this->page([$this->word(1)], 1, 2, 3))
            ->push(['pagination' => $pagination, 'words' => $words], $status);

        $this->sync(['--apply' => true])->expectsOutput($message)->assertFailed();
        Http::assertSentCount(2);
        $this->assertDatabaseCount('words', 0);
        $this->assertDatabaseCount('user_word_progress', 0);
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

    public function test_repeated_imports_keep_five_complete_snapshots_and_a_failed_run_keeps_them_intact(): void
    {
        $page = $this->page([$this->word(64)]);
        $responses = Http::fakeSequence(DictionaryClient::URL)->push($page);
        foreach (range(1, 5) as $i) {
            $responses->push($page + ['snapshot_sequence' => $i]);
        }
        $responses->pushStatus(429);

        $disk = Storage::disk('local');
        $this->sync(['--apply' => true])->expectsOutput('Добавлено слов: 1. Скачано дорожек: 0.')->assertSuccessful();
        $first = $disk->directories('english-galaxy/snapshots')[0];
        for ($i = 1; $i <= 5; $i++) {
            $this->travel($i)->minutes();
            $this->sync(['--apply' => true])->expectsOutput('Добавлено слов: 0. Скачано дорожек: 0.')->assertSuccessful();
        }
        $snapshots = $disk->directories('english-galaxy/snapshots');
        $this->assertCount(5, $snapshots);
        $this->assertNotContains($first, $snapshots);
        $this->sync(['--apply' => true])->assertFailed();
        $this->assertSame($snapshots, $disk->directories('english-galaxy/snapshots'));
    }

    public function test_new_external_id_adds_a_shared_card_without_rewriting_a_known_word_or_progress(): void
    {
        [$user, $other] = User::factory()->count(2)->create();
        $manual = $user->personalWords()->create(['english' => 'table', 'russian' => 'стол']);
        Http::fakeSequence(DictionaryClient::URL)
            ->push($this->page([$this->word(26410, 'table', 'стол')]))
            ->push($this->page([$this->word(26410, 'table', 'таблица', ['level' => 7]), $this->word(29870, 'absent', 'отсутствующий', ['level' => 2])]));

        $this->sync(['--apply' => true])->assertSuccessful();
        $word = Word::shared()->where('english_galaxy_id', 26410)->sole();
        $this->assertDatabaseCount('user_word_progress', 0);
        $this->actingAs($other)->getJson('/api/words?search=table&level=A0&status=new')->assertOk()
            ->assertJsonPath('data.0.id', $word->id)->assertJsonPath('data.0.is_personal', false)
            ->assertJsonMissingPath('data.0.english_galaxy_id');
        $this->actingAs($user)->getJson('/api/words?source=mine')->assertOk()->assertJsonPath('data.0.id', $manual->id);

        $progress = $user->wordProgress()->create(['word_id' => $word->id]);
        $progress->forceFill(['shown_count' => 4, 'learned_at' => now()])->save();
        $before = $progress->fresh()->getRawOriginal();
        $this->sync(['--apply' => true])->expectsOutput('Добавлено слов: 1. Скачано дорожек: 0.')->assertSuccessful();
        $this->assertSame($before, $progress->fresh()->getRawOriginal());
        $this->assertSame('стол', $word->fresh()->russian);
        $this->assertSame('A0', $word->fresh()->level);
        $this->getJson('/api/words?level=A1&status=new')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.english', 'absent');
        $this->getJson('/api/words?level=A0&status=learned')->assertOk()->assertJsonPath('data.0.id', $word->id);
    }

    public function test_import_reuses_local_tracks_downloads_missing_audio_and_serves_it_to_authenticated_users(): void
    {
        [$owner, $other] = User::factory()->count(2)->create();
        $this->seed(StarterWordSeeder::class);
        $tracks = [
            ['accent' => 'en-am', 'url' => 'https://api-prod-englishgalaxy.e-legion.amdemo.ru/storage/123/table.mp3'],
            ['accent' => 'en-br', 'url' => 'https://api-prod-englishgalaxy.e-legion.amdemo.ru/storage/456/table.mp3'],
        ];
        $disk = Storage::disk('local');
        $export = app(DictionaryExport::class)->save([$this->word(26410, 'table', 'стол', ['audio' => $tracks])], []);
        $disk->put('mp3/26410-table-en-US.mp3', 'US recording');
        $options = ['--apply' => true, '--from-export' => $disk->path($export), '--audio-dir' => $disk->path('mp3')];
        $gbPath = Recordings::GATEWAY.'/storage/456/table.mp3';
        Http::fake([$gbPath => Http::response('ID3 UK recording', 200, ['Content-Type' => 'audio/mpeg'])]);

        $this->artisan('english-galaxy:sync', $options)->expectsOutput('Добавлено слов: 1. Скачано дорожек: 1.')->assertSuccessful();
        $this->artisan('english-galaxy:sync', $options)->expectsOutput('Добавлено слов: 0. Скачано дорожек: 0.')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === $gbPath && ! $request->hasHeader('Authorization'));

        $word = Word::shared()->where('english_galaxy_id', 26410)->sole();
        $this->assertCount(2, $disk->allFiles('english-galaxy-recordings'));
        $this->actingAs($owner)->postJson('/api/study-words', ['word_ids' => [$word->id]])->assertOk();
        $url = $this->postJson('/api/study-sessions', ['mode' => 'en'])->assertCreated()->json('cards.0.word.audio.en-GB.url');
        $this->assertSame($word->audio['en-GB']['url'], $url);
        $response = $this->actingAs($other)->get($url)->assertOk()->assertHeader('Content-Type', 'audio/mpeg');
        $this->assertSame('ID3 UK recording', $response->baseResponse->getFile()->getContent());
        auth()->logout();
        $this->getJson($url)->assertUnauthorized();

        $gb = collect($disk->allFiles('english-galaxy-recordings'))->first(fn (string $path): bool => str_ends_with($path, '-en-GB.mp3'));
        $disk->delete($gb);
        $this->artisan('english-galaxy:sync', $options)->expectsOutput('Добавлено слов: 0. Скачано дорожек: 1.')->assertSuccessful();
        $this->assertSame($url, $word->fresh()->audio['en-GB']['url']);
        $this->assertSame('ID3 UK recording', $disk->get($gb));
    }

    public function test_audio_failure_rolls_back_words_and_keeps_the_complete_snapshot(): void
    {
        Http::fake([
            DictionaryClient::URL => Http::response($this->page([$this->word(1), $this->word(2, 'stop', 'стоп', [
                'audio' => [['url' => Recordings::GATEWAY.'/storage/123/stop.mp3']],
            ])])),
            Recordings::GATEWAY.'/storage/123/stop.mp3' => Http::response('', 503),
        ]);
        $this->sync(['--apply' => true])->expectsOutput('English Galaxy ID 2, озвучка unknown: HTTP 503.')->assertFailed();
        $this->assertDatabaseCount('words', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('english-galaxy-recordings'));
        $this->assertCount(1, Storage::disk('local')->directories('english-galaxy/snapshots'));
    }

    private function sync(array $arguments = []): PendingCommand
    {
        return $this->artisan('english-galaxy:sync', ['--prompt-token' => true] + $arguments)
            ->expectsQuestion('Токен сессии English Galaxy', 'test-session-token');
    }

    private function word(int $id, string $english = 'word', string $russian = 'слово', array $overrides = []): array
    {
        return $overrides + [
            'id' => $id, 'word' => $english, 'translation' => $russian, 'level' => 1, 'studyProgress' => 1, 'repeated' => 5,
        ];
    }

    private function page(array $words, int $page = 1, int $last = 1, ?int $total = null): array
    {
        return ['pagination' => ['total' => $total ?? count($words), 'currentPage' => $page, 'lastPage' => $last], 'words' => $words];
    }
}
