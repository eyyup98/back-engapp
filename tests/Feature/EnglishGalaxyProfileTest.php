<?php

namespace Tests\Feature;

use App\EnglishGalaxy\DictionaryClient;
use App\EnglishGalaxy\ProfileSync;
use App\EnglishGalaxy\WordImporter;
use App\Jobs\SyncEnglishGalaxyCatalog;
use App\Models\User;
use App\Models\Word;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EnglishGalaxyProfileTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/english-galaxy/sync';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        Queue::fake();
        config(['services.english_galaxy.token' => null, 'services.english_galaxy.audio_directory' => null, 'services.english_galaxy.transfer_export' => null]);
    }

    public function test_profile_requires_permission_and_never_queues_or_returns_a_plaintext_token(): void
    {
        [$owner, $other] = User::factory()->count(2)->create();
        config(['services.english_galaxy.sync_user_id' => $owner->id]);

        $this->getJson(self::PATH)->assertUnauthorized();
        $this->actingAs($other)->getJson('/api/me')->assertJsonPath('user.can_sync_english_galaxy', false);
        $this->getJson(self::PATH)->assertForbidden();
        $this->postJson(self::PATH, ['token' => 'other-user-token'])->assertForbidden();
        Queue::assertNothingPushed();

        $this->actingAs($owner)->getJson('/api/me')->assertJsonPath('user.can_sync_english_galaxy', true);
        $this->getJson(self::PATH)->assertExactJson(['state' => 'idle']);
        $this->postJson(self::PATH)->assertExactJson(['state' => 'token_required']);
        $this->postJson(self::PATH.'?token=query-token')->assertExactJson(['state' => 'token_required']);
        Queue::assertNothingPushed();

        Http::fakeSequence(DictionaryClient::URL)
            ->pushStatus(401)
            ->push($this->page([['id' => 35, 'word' => 'soon', 'translation' => 'скоро', 'level' => 3]]))
            ->push($this->page([['id' => 35, 'word' => 'soon', 'translation' => 'вскоре', 'level' => 3]]));

        $this->postJson(self::PATH, ['token' => 'expired-session-token'])->assertAccepted()->assertExactJson(['state' => 'running']);
        $this->postJson(self::PATH, ['token' => 'duplicate-session-token'])->assertAccepted()->assertExactJson(['state' => 'running']);
        Queue::assertPushed(SyncEnglishGalaxyCatalog::class, 1);
        $this->runJob(0);
        $this->getJson(self::PATH)->assertJsonPath('state', 'token_required')->assertDontSee('expired-session-token');
        $this->assertNull($owner->fresh()->getRawOriginal('english_galaxy_token'));
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->postJson(self::PATH, ['token' => 'active-session-token'])->assertAccepted()->assertDontSee('active-session-token');
        $this->runJob(1);
        $this->getJson(self::PATH)->assertExactJson([
            'state' => 'succeeded', 'added' => 1, 'downloaded_tracks' => 0,
            'downloaded_images' => 0, 'reused_images' => 0, 'unavailable_images' => 0, 'missing_images' => 1,
        ]);
        $row = $owner->fresh();
        $this->assertNotSame('active-session-token', $row->getRawOriginal('english_galaxy_token'));
        $this->assertSame('active-session-token', $row->english_galaxy_token);
        $this->assertArrayNotHasKey('english_galaxy_token', $row->toArray());

        $this->actingAs($row)->postJson(self::PATH)->assertAccepted();
        $this->runJob(2);
        $this->getJson(self::PATH)->assertExactJson([
            'state' => 'succeeded', 'added' => 0, 'downloaded_tracks' => 0,
            'downloaded_images' => 0, 'reused_images' => 0, 'unavailable_images' => 0, 'missing_images' => 1,
        ]);
        $this->assertSame('скоро', Word::shared()->sole()->russian);
        Http::assertSentCount(3);
        $this->assertSame(['Bearer active-session-token'], Http::recorded()[2][0]->header('Authorization'));
    }

    public function test_profile_starts_with_a_read_only_level_preview_for_legacy_links(): void
    {
        $owner = User::factory()->create();
        config(['services.english_galaxy.sync_user_id' => $owner->id]);
        foreach ([11, 12] as $id) {
            $word = $owner->personalWords()->create(['english' => "word {$id}", 'russian' => "слово {$id}"]);
            DB::table(WordImporter::LEGACY_LINKS)->insert(['user_id' => $owner->id, 'word_id' => $word->id, 'english_galaxy_id' => $id]);
        }
        $old = Word::create(['english' => 'table', 'russian' => 'стол', 'level' => 'A0']);
        Http::fake([DictionaryClient::URL => Http::response($this->page([
            ['id' => 11, 'word' => 'word 11', 'translation' => 'слово 11', 'level' => 3],
            ['id' => 12, 'word' => 'word 12', 'translation' => 'слово 12'],
        ]))]);

        $this->actingAs($owner)->postJson(self::PATH, ['token' => 'preview-session-token'])->assertAccepted();
        $this->runJob(0);
        $preview = $this->getJson(self::PATH)->assertJsonPath('state', 'preview')->assertJsonPath('total', 2)
            ->assertJsonPath('matched', 1)->assertJsonPath('missing_level_ids', [12])->json();
        Storage::disk('local')->assertExists('english-galaxy/snapshots/'.$preview['snapshot'].'/levels.json');
        $this->assertFalse($old->fresh()->trashed());
        $this->assertSame(2, $owner->personalWords()->count());
        $this->assertDatabaseCount('user_word_progress', 0);
    }

    private function runJob(int $index): void
    {
        $job = Queue::pushed(SyncEnglishGalaxyCatalog::class)[$index];
        $candidate = Cache::store('database')->get('english-galaxy:candidate:'.$job->run);
        if ($candidate !== null) {
            $token = Crypt::decryptString($candidate);
            $this->assertNotSame($token, $candidate);
            $this->assertStringNotContainsString($token, serialize($job));
        }
        $job->handle(app(ProfileSync::class));
    }

    private function page(array $words): array
    {
        return ['pagination' => ['total' => count($words), 'currentPage' => 1, 'lastPage' => 1], 'words' => $words];
    }
}
