<?php

namespace App\EnglishGalaxy;

use App\Models\User;
use Illuminate\Cache\DatabaseLock;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use SensitiveParameter;

final class CatalogSync
{
    private const LOCK = 'english-galaxy:catalog';

    public const LEASE_SECONDS = 1800;

    public function __construct(
        private DictionaryClient $client,
        private DictionaryExport $export,
        private WordImporter $importer,
        private Illustrations $illustrations,
    ) {}

    public static function lock(?string $owner = null): DatabaseLock
    {
        return Cache::store('database')->lock(self::LOCK, self::LEASE_SECONDS, $owner);
    }

    public static function tokenFor(?User $user): ?string
    {
        try {
            $token = $user?->english_galaxy_token ?? config('services.english_galaxy.token');
        } catch (DecryptException) {
            return null;
        }

        return is_string($token) && self::validToken($token) ? $token : null;
    }

    public static function validToken(#[SensitiveParameter] string $token): bool
    {
        return strlen($token) <= 8192 && preg_match('#\A[A-Za-z0-9._~+/=-]+\z#D', $token) === 1;
    }

    public function snapshot(#[SensitiveParameter] string $token, DatabaseLock $lock): array
    {
        $data = $this->client->fetch($token);
        if (! $lock->isOwnedByCurrentProcess()) {
            throw new RuntimeException('Истекло время обновления словаря.');
        }

        $path = $this->export->save($data['words'], $data['pages']);

        return ['words' => $data['words'], 'directory' => Storage::disk('local')->path($path)];
    }

    public function apply(array $words, DatabaseLock $lock, ?string $audioDirectory = null): array
    {
        if (! $lock->isOwnedByCurrentProcess()) {
            throw new RuntimeException('Истекло время обновления словаря.');
        }

        $result = $this->importer->apply($words, $audioDirectory ?? config('services.english_galaxy.audio_directory'), $lock);
        $sources = [];
        foreach ($words as $word) {
            $sources[$word['id']] = $word['image'] ?? null;
        }

        return $result + $this->illustrations->apply($sources, $lock);
    }
}
