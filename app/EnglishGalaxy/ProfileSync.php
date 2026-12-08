<?php

namespace App\EnglishGalaxy;

use App\Jobs\SyncEnglishGalaxyCatalog;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;
use Throwable;

final class ProfileSync
{
    public function __construct(
        private CatalogSync $sync,
        private DictionaryExport $export,
        private WordImporter $importer,
    ) {}

    public function status(User $user): array
    {
        $data = Cache::store('database')->get($this->stateKey($user->id));
        if ($data === null) {
            return ['state' => 'idle'];
        }
        if ($data['state'] === 'running' && ! CatalogSync::lock($data['run'])->isOwnedByCurrentProcess()) {
            return ['state' => 'failed', 'message' => 'Обновление прервалось. Попробуйте ещё раз.'];
        }
        unset($data['run']);

        return $data;
    }

    public function start(User $user, #[SensitiveParameter] ?string $candidate): array
    {
        $lock = CatalogSync::lock();
        if (! $lock->get()) {
            $current = $this->status($user);

            return $current['state'] === 'running' ? $current : ['state' => 'busy'];
        }

        $queued = false;
        $run = $lock->owner();
        try {
            if ($candidate === null && CatalogSync::tokenFor($user) === null) {
                return $this->saveStatus($user->id, ['state' => 'token_required']);
            }
            if ($candidate !== null) {
                Cache::store('database')->put($this->candidateKey($run), Crypt::encryptString($candidate), CatalogSync::LEASE_SECONDS);
            }

            $this->saveStatus($user->id, ['state' => 'running', 'run' => $run]);
            SyncEnglishGalaxyCatalog::dispatch($user->id, $run)->onConnection('background');
            $queued = true;

            return ['state' => 'running'];
        } catch (Throwable) {
            Cache::store('database')->forget($this->candidateKey($run));

            return $this->saveStatus($user->id, ['state' => 'failed', 'message' => 'Не удалось запустить обновление словаря.']);
        } finally {
            if (! $queued) {
                $lock->release();
            }
        }
    }

    public function run(int $userId, string $run): void
    {
        $lock = CatalogSync::lock($run);
        if (! $lock->isOwnedByCurrentProcess()) {
            return;
        }

        try {
            $user = User::find($userId);
            if (! $user?->canSyncEnglishGalaxy()) {
                $this->saveStatus($userId, ['state' => 'failed', 'message' => 'Доступ к обновлению словаря закрыт.']);

                return;
            }

            $encrypted = Cache::store('database')->pull($this->candidateKey($run));
            $token = $encrypted === null ? CatalogSync::tokenFor($user) : Crypt::decryptString($encrypted);
            if ($token === null) {
                $this->saveStatus($userId, ['state' => 'token_required']);

                return;
            }

            $snapshot = $this->sync->snapshot($token, $lock);
            if ($encrypted !== null) {
                $user->forceFill(['english_galaxy_token' => $token])->save();
            }

            if ($this->importer->transferRequired()) {
                $result = $this->preview($snapshot['directory']);
            } else {
                $result = ['state' => 'succeeded'] + $this->sync->apply($snapshot['words'], $lock);
            }
        } catch (DictionaryRequestFailed $failure) {
            $result = in_array($failure->status, [401, 403], true)
                ? ['state' => 'token_required', 'message' => 'English Galaxy отклонил токен. Введите актуальный токен.']
                : ['state' => 'failed', 'message' => $failure->getMessage()];
        } catch (Throwable) {
            $result = ['state' => 'failed', 'message' => 'Не удалось обновить словарь. Попробуйте ещё раз.'];
        } finally {
            if ($lock->isOwnedByCurrentProcess()) {
                if (isset($result)) {
                    $this->saveStatus($userId, $result);
                }
                $lock->release();
            }
        }
    }

    private function preview(string $directory): array
    {
        $source = config('services.english_galaxy.transfer_export');
        $ids = $source === null
            ? DB::table(WordImporter::LEGACY_LINKS)->distinct()->orderBy('english_galaxy_id')->pluck('english_galaxy_id')->all()
            : array_column($this->export->read($source), 'id');
        $levels = $this->export->levels($directory.'/levels.json');
        $missing = array_values(array_diff($ids, array_keys($levels)));

        return [
            'state' => 'preview',
            'snapshot' => basename($directory),
            'total' => count($ids),
            'matched' => count($ids) - count($missing),
            'missing_level_ids' => $missing,
        ];
    }

    private function saveStatus(int $userId, array $status): array
    {
        Cache::store('database')->put($this->stateKey($userId), $status, now()->addDays(7));

        return $status;
    }

    private function stateKey(int $userId): string
    {
        return "english-galaxy:status:{$userId}";
    }

    private function candidateKey(string $run): string
    {
        return "english-galaxy:candidate:{$run}";
    }
}
