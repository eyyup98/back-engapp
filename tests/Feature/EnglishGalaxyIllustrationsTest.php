<?php

namespace Tests\Feature;

use App\EnglishGalaxy\DictionaryClient;
use App\EnglishGalaxy\DictionaryExport;
use App\EnglishGalaxy\Illustrations;
use App\EnglishGalaxy\Recordings;
use App\Models\StudySession;
use App\Models\User;
use App\Models\Word;
use Database\Seeders\StarterWordSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EnglishGalaxyIllustrationsTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE = 'https://api-prod-englishgalaxy.e-legion.amdemo.ru/storage/123/table.png';

    private const OLD_SOURCE = 'https://api-prod-englishgalaxy.e-legion.amdemo.ru/storage/124/table.png';

    private const RETRY_SOURCE = 'https://api-prod-englishgalaxy.e-legion.amdemo.ru/storage/125/retry.png';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['services.english_galaxy.audio_directory' => null]);
    }

    public function test_backfill_matches_original_ids_reuses_files_and_retries_failures_without_changing_word_data(): void
    {
        $known = $this->importedWord(101, 'table');
        $retry = $this->importedWord(102, 'retry');
        $missing = $this->importedWord(103, 'missing');
        $older = $this->importedWord(104, 'older');
        $archived = $this->importedWord(105, 'archived');
        $archived->delete();
        $user = User::factory()->create();
        $manual = $user->personalWords()->create(['english' => 'table', 'russian' => 'личный перевод']);
        $progress = $user->wordProgress()->create(['word_id' => $known->id]);
        $progress->forceFill(['shown_count' => 7, 'learned_at' => now()])->save();
        $history = $user->studySessions()->create(['mode' => 'en', 'cards' => [['word' => ['id' => $known->id]]]]);
        $beforeWord = $known->fresh()->getRawOriginal();
        unset($beforeWord['image_source']);
        $beforeProgress = $progress->fresh()->getRawOriginal();
        $beforeHistory = $history->fresh()->getRawOriginal();

        $this->snapshot([$this->entry(101, self::OLD_SOURCE), $this->entry(104, self::OLD_SOURCE), $this->entry(103, self::SOURCE)]);
        $this->travel(1)->minute();
        $this->snapshot([
            $this->entry(101, self::SOURCE), $this->entry(102, self::RETRY_SOURCE), $this->entry(103, null),
            $this->entry(105, self::RETRY_SOURCE), $this->entry(999, self::RETRY_SOURCE),
        ]);
        $truncated = substr($this->png(), 0, -12);
        $path = Illustrations::path(hash('sha256', self::SOURCE));
        Storage::disk('local')->put($path, $truncated);
        $this->assertNull(Illustrations::mimeType(Storage::disk('local')->path($path)));
        Http::fake([
            $this->gateway(self::SOURCE) => Http::response($this->png()),
            $this->gateway(self::OLD_SOURCE) => Http::response($this->png()),
            $this->gateway(self::RETRY_SOURCE) => Http::sequence()->push($truncated)->push($this->png()),
        ]);

        $this->artisan('english-galaxy:backfill-images')
            ->expectsOutput('Иллюстрации: скачано 2, переиспользовано 0, недоступно 1, без ссылки 1.')->assertSuccessful();
        $this->assertSame(self::SOURCE, $known->fresh()->image_source);
        $this->assertSame(self::OLD_SOURCE, $older->fresh()->image_source);
        $this->assertNull($retry->fresh()->image_source);
        $this->assertNull($missing->fresh()->image_source);
        $this->assertNull($archived->fresh()->image_source);
        $this->assertNull($manual->fresh()->image_source);
        $this->artisan('english-galaxy:backfill-images')
            ->expectsOutput('Иллюстрации: скачано 1, переиспользовано 2, недоступно 0, без ссылки 1.')->assertSuccessful();
        $this->artisan('english-galaxy:backfill-images')
            ->expectsOutput('Иллюстрации: скачано 0, переиспользовано 3, недоступно 0, без ссылки 1.')->assertSuccessful();
        Http::assertSentCount(4);
        Http::assertNotSent(fn (Request $request): bool => $request->hasHeader('Authorization'));
        $this->assertCount(3, Storage::disk('local')->allFiles('english-galaxy-images'));
        $this->assertSame(self::RETRY_SOURCE, $retry->fresh()->image_source);
        $afterWord = $known->fresh()->getRawOriginal();
        unset($afterWord['image_source']);
        $this->assertSame($beforeWord, $afterWord);
        $this->assertSame($beforeProgress, $progress->fresh()->getRawOriginal());
        $this->assertSame($beforeHistory, $history->fresh()->getRawOriginal());
    }

    public function test_sync_imports_images_from_the_api_and_saved_pages_and_keeps_previous_image_on_failure(): void
    {
        $entries = [$this->entry(101, self::SOURCE), $this->entry(102, self::SOURCE), $this->entry(103, self::RETRY_SOURCE),
            $this->entry(104, ['unexpected' => 'image']), $this->entry(105, null)];
        $changed = $entries;
        $changed[0]['image'] = self::OLD_SOURCE;
        Http::fake([
            DictionaryClient::URL => Http::sequence()->push($this->page($entries))->push($this->page($changed)),
            $this->gateway(self::SOURCE) => Http::response($this->png(), 200, ['Content-Type' => 'image/png']),
            $this->gateway(self::RETRY_SOURCE) => Http::sequence()->push('not an image')->push($this->png()),
            $this->gateway(self::OLD_SOURCE) => Http::failedConnection(),
        ]);
        $options = ['--apply' => true, '--prompt-token' => true];
        $this->artisan('english-galaxy:sync', $options)->expectsQuestion('Токен сессии English Galaxy', 'test-session-token')
            ->expectsOutput('Добавлено слов: 5. Скачано дорожек: 0.')
            ->expectsOutput('Иллюстрации: скачано 1, переиспользовано 0, недоступно 2, без ссылки 1.')->assertSuccessful();
        $word = Word::where('english_galaxy_id', 101)->sole();
        $url = $word->image_url;
        $this->assertNotNull($url);
        $directory = Storage::disk('local')->directories('english-galaxy/snapshots')[0];
        $this->assertSame(self::SOURCE, app(DictionaryExport::class)->read(Storage::disk('local')->path($directory))[0]['image']);

        $this->artisan('english-galaxy:sync', $options)->expectsQuestion('Токен сессии English Galaxy', 'test-session-token')
            ->expectsOutput('Добавлено слов: 0. Скачано дорожек: 0.')
            ->expectsOutput('Иллюстрации: скачано 1, переиспользовано 1, недоступно 2, без ссылки 1.')->assertSuccessful();
        $this->assertSame($url, $word->fresh()->image_url);
        $this->assertSame(self::RETRY_SOURCE, Word::where('english_galaxy_id', 103)->sole()->image_source);
        $this->assertDatabaseCount('words', 5);
        $this->assertCount(2, Storage::disk('local')->allFiles('english-galaxy-images'));
        $this->assertDatabaseCount('user_word_progress', 0);
    }

    public function test_settings_control_images_in_learning_and_review_packets_and_route_checks_word_access(): void
    {
        $this->seed(StarterWordSeeder::class);
        [$user, $other] = User::factory()->count(2)->create();
        $word = $this->importedWord(101, 'table');
        $word->forceFill([
            'image_source' => self::SOURCE,
            'audio' => ['en-GB' => ['url' => 'https://example.test/table.mp3']],
        ])->save();
        $path = Illustrations::path(hash('sha256', self::SOURCE));
        Storage::disk('local')->put($path, $this->png());
        $url = $word->image_url;
        $personal = $other->personalWords()->create(['english' => 'table', 'russian' => 'личный перевод']);
        $personal->forceFill(['image_source' => self::SOURCE])->save();
        $this->getJson($url)->assertUnauthorized();
        $response = $this->actingAs($user)->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame($this->png(), $response->baseResponse->getFile()->getContent());
        $this->getJson($personal->image_url)->assertNotFound();
        $this->getJson(str_replace(hash('sha256', self::SOURCE), hash('sha256', self::OLD_SOURCE), $url))->assertNotFound();
        $this->getJson('/api/me')->assertJsonPath('user.study_settings.show_illustrations', true);
        $user->wordProgress()->create(['word_id' => $word->id]);
        $settings = ['methods' => ['en_card', 'ru_card', 'listening', 'spelling'], 'accent' => 'en-GB'];
        $this->patchJson('/api/study-settings', $settings)->assertOk()->assertJsonPath('study_settings.show_illustrations', true);
        $packet = $this->postJson('/api/study-sessions', [])->assertCreated()->assertJsonCount(4, 'cards')->json();
        foreach ($packet['cards'] as $card) {
            $this->assertArrayNotHasKey('image_source', $card['word']);
            if ($card['method'] === 'listening') {
                $this->assertArrayNotHasKey('image_url', $card['word']);
            } else {
                $this->assertSame($url, $card['word']['image_url']);
            }
        }
        $this->assertSame($packet['cards'], StudySession::findOrFail($packet['id'])->cards);
        $user->wordProgress()->sole()->forceFill(['learned_at' => now(), 'next_review_at' => now()->addDay()])->save();
        $review = ['catalog' => ['section' => 'A0', 'status' => 'learned']];
        foreach (['en_card', 'ru_card', 'listening', 'spelling'] as $method) {
            $this->patchJson('/api/study-settings', ['methods' => [$method]] + $settings)->assertOk();
            $card = $this->postJson('/api/study-sessions', $review)->assertCreated()
                ->assertJsonPath('cards.0.kind', 'review')->assertJsonPath('cards.0.method', $method)->json('cards.0');
            $this->assertSame($method === 'listening' ? null : $url, $card['word']['image_url'] ?? null);
        }
        $this->patchJson('/api/study-settings', $settings + ['show_illustrations' => false])->assertOk()
            ->assertJsonPath('study_settings.show_illustrations', false);
        $this->patchJson('/api/study-settings', $settings)->assertOk()->assertJsonPath('study_settings.show_illustrations', false);
        $this->getJson('/api/me')->assertJsonPath('user.study_settings.show_illustrations', false);
        $this->postJson('/api/study-sessions', $review)->assertCreated()->assertJsonMissingPath('cards.0.word.image_url');
        $this->patchJson('/api/study-settings', $settings + ['show_illustrations' => 'false'])
            ->assertUnprocessable()->assertJsonValidationErrors('show_illustrations');
        $this->actingAs($other)->getJson('/api/me')->assertJsonPath('user.study_settings.show_illustrations', true);
        $this->get($url)->assertOk();
        Storage::disk('local')->delete($path);
        $this->getJson($url)->assertNotFound();
    }

    private function importedWord(int $id, string $english): Word
    {
        $word = new Word(['english' => $english, 'russian' => 'перевод '.$id, 'level' => 'A0']);
        $word->english_galaxy_id = $id;
        $word->save();

        return $word;
    }

    private function entry(int $id, mixed $image): array
    {
        return ['id' => $id, 'word' => 'word '.$id, 'translation' => 'слово '.$id, 'level' => 1, 'image' => $image];
    }

    private function page(array $words): array
    {
        return ['pagination' => ['total' => count($words), 'currentPage' => 1, 'lastPage' => 1], 'words' => $words];
    }

    private function snapshot(array $words): void
    {
        app(DictionaryExport::class)->save($words, [1 => json_encode($this->page($words), JSON_THROW_ON_ERROR)]);
    }

    private function gateway(string $source): string
    {
        return Recordings::GATEWAY.parse_url($source, PHP_URL_PATH);
    }

    private function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4//8/AAX+Av4N70a4AAAAAElFTkSuQmCC', true);
    }
}
