<?php

namespace App\EnglishGalaxy;

use App\Models\Word;
use Illuminate\Cache\DatabaseLock;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class Illustrations
{
    private const MAX_BYTES = 20 * 1024 * 1024;

    public function apply(array $sources, DatabaseLock $lock): array
    {
        $counts = ['downloaded_images' => 0, 'reused_images' => 0, 'unavailable_images' => 0, 'missing_images' => 0];
        $groups = [];
        $words = Word::shared()->whereIn('english_galaxy_id', array_keys($sources))->get(['id', 'english_galaxy_id', 'image_source']);
        foreach ($words as $word) {
            $source = $sources[$word->english_galaxy_id];
            if ($source === null || $source === '') {
                $counts['missing_images']++;

                continue;
            }
            $url = $this->downloadUrl($source);
            if ($url === null) {
                $counts['unavailable_images']++;

                continue;
            }
            $hash = hash('sha256', $source);
            $groups[$hash] ??= ['source' => $source, 'url' => $url, 'words' => []];
            $groups[$hash]['words'][] = $word;
        }

        $disk = Storage::disk('local');
        foreach (array_chunk($groups, 16, preserve_keys: true) as $batch) {
            $this->checkLock($lock);
            $pending = [];
            foreach ($batch as $hash => $group) {
                if (self::mimeType($disk->path(self::path($hash))) !== null) {
                    $this->attach($group['words'], $group['source']);
                    $counts['reused_images']++;
                } else {
                    $pending[$hash] = $group;
                }
            }
            if ($pending === []) {
                continue;
            }

            $responses = Http::pool(function (Pool $pool) use ($pending): void {
                foreach ($pending as $hash => $group) {
                    $pool->as($hash)->withoutRedirecting()->connectTimeout(6)->timeout(30)->get($group['url']);
                }
            });
            $this->checkLock($lock);
            foreach ($pending as $hash => $group) {
                $response = $responses[$hash] ?? null;
                if (! $response instanceof Response || ! $response->ok() || ! $this->save($hash, $response->body())) {
                    $counts['unavailable_images']++;

                    continue;
                }
                $this->attach($group['words'], $group['source']);
                $counts['downloaded_images']++;
            }
        }

        return $counts;
    }

    private function checkLock(DatabaseLock $lock): void
    {
        if (! $lock->isOwnedByCurrentProcess()) {
            throw new RuntimeException('Истекло время обновления словаря.');
        }
    }

    private function attach(array $words, string $source): void
    {
        foreach ($words as $word) {
            if ($word->image_source !== $source) {
                // Backfilling an illustration must leave the word and its timestamps intact.
                DB::table('words')->where('id', $word->id)->update(['image_source' => $source]);
            }
        }
    }

    private function downloadUrl(mixed $source): ?string
    {
        if (! is_string($source) || preg_match('/[\x00-\x20\x7f]/', $source) || str_contains($source, '\\')) {
            return null;
        }
        $parts = parse_url($source);
        if (($parts['scheme'] ?? null) !== 'https'
            || ! in_array($parts['host'] ?? null, ['api-prod-englishgalaxy.e-legion.amdemo.ru', 'api-prod-englishgalaxy.proxy-galaxy.com'], true)
            || isset($parts['port']) || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])
            || ! preg_match('#^/storage/([0-9]+)/([^/]+)$#D', $parts['path'] ?? '', $matches)) {
            return null;
        }
        $filename = rawurldecode($matches[2]);
        if (preg_match('#[/\\\\\x00-\x1f\x7f]#', $filename)
            || ! preg_match('/\.(?:jpe?g|png|webp|gif)$/iD', $filename)) {
            return null;
        }

        return Recordings::GATEWAY.'/storage/'.$matches[1].'/'.$matches[2];
    }

    private function save(string $hash, string $bytes): bool
    {
        if (self::completeImageType($bytes) === null) {
            return false;
        }
        $disk = Storage::disk('local');
        $path = self::path($hash);
        $temporary = $path.'.'.Str::ulid().'.tmp';
        try {
            return $disk->put($temporary, $bytes, ['visibility' => 'public', 'directory_visibility' => 'public'])
                && $disk->move($temporary, $path);
        } finally {
            $disk->delete($temporary);
        }
    }

    public static function path(string $hash): string
    {
        return 'english-galaxy-images/'.$hash;
    }

    public static function mimeType(string $path): ?string
    {
        if (! is_file($path) || ! is_readable($path) || filesize($path) > self::MAX_BYTES) {
            return null;
        }
        $bytes = @file_get_contents($path);

        return $bytes === false ? null : self::completeImageType($bytes);
    }

    private static function completeImageType(string $bytes): ?string
    {
        $size = strlen($bytes);
        if ($size === 0 || $size > self::MAX_BYTES) {
            return null;
        }
        $mime = @getimagesizefromstring($bytes)['mime'] ?? null;
        $complete = match ($mime) {
            'image/png' => self::completePng($bytes),
            'image/jpeg' => str_ends_with($bytes, "\xff\xd9"),
            'image/gif' => str_ends_with($bytes, "\x3b"),
            'image/webp' => $size >= 12 && unpack('V', substr($bytes, 4, 4))[1] + 8 === $size,
            default => false,
        };

        return $complete ? $mime : null;
    }

    private static function completePng(string $bytes): bool
    {
        $size = strlen($bytes);
        // Check the entire chunk stream, including its CRCs and final IEND.
        for ($offset = 8; $offset + 12 <= $size; $offset = $end) {
            $length = unpack('N', substr($bytes, $offset, 4))[1];
            $end = $offset + 12 + $length;
            if ($end > $size) {
                return false;
            }
            $chunk = substr($bytes, $offset + 4, $length + 4);
            if (hash('crc32b', $chunk, binary: true) !== substr($bytes, $end - 4, 4)) {
                return false;
            }
            if (str_starts_with($chunk, 'IEND')) {
                return $length === 0 && $end === $size;
            }
        }

        return false;
    }
}
