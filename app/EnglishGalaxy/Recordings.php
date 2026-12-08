<?php

namespace App\EnglishGalaxy;

use App\Models\Word;
use FilesystemIterator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class Recordings
{
    public const VARIANT_PATTERN = '(?:en-US|en-GB|unknown)(?:-[0-9]+)?';

    private const ACCENTS = ['en-am' => 'en-US', 'en-br' => 'en-GB'];

    public const GATEWAY = 'https://api-prod-englishgalaxy.proxy-galaxy.com';

    public function indexDirectory(string $directory): array
    {
        if (! is_dir($directory) || ! is_readable($directory)) {
            throw new RuntimeException('Каталог MP3 недоступен.');
        }

        $paths = [];
        foreach (new FilesystemIterator($directory) as $file) {
            if (! preg_match('/^([1-9][0-9]*)-.+-('.self::VARIANT_PATTERN.')\.mp3$/D', $file->getFilename(), $matches)) {
                continue;
            }
            [, $id, $variant] = $matches;
            if (isset($paths[$id][$variant])) {
                throw new RuntimeException("В каталоге несколько MP3 для карточки {$id} и варианта {$variant}.");
            }
            if ($file->isLink() || ! $file->isFile() || ! $file->isReadable() || $file->getSize() === 0) {
                throw new RuntimeException("MP3 карточки {$id} ({$variant}) пуст или недоступен.");
            }
            $paths[$id][$variant] = $file->getPathname();
        }

        return $paths;
    }

    public function sources(int $id, array $tracks): array
    {
        $sources = $seen = $counts = [];
        foreach ($tracks as $track) {
            $url = $track['url'] ?? null;
            $accent = $track['accent'] ?? null;
            $parts = is_string($url) ? parse_url($url) : false;
            if (($parts['scheme'] ?? null) !== 'https' || empty($parts['host']) || isset($parts['user'])
                || preg_match('/[\x00-\x20\x7f]/', $url) || str_contains($url, '\\')
                || ($accent !== null && ! is_string($accent))) {
                throw new RuntimeException("Неверная запись озвучки для English Galaxy ID {$id}.");
            }

            $variant = self::ACCENTS[$accent] ?? 'unknown';
            if (isset($seen[$variant][$url])) {
                continue;
            }
            $seen[$variant][$url] = true;
            $counts[$variant] = ($counts[$variant] ?? 0) + 1;
            $key = $counts[$variant] === 1 ? $variant : $variant.'-'.$counts[$variant];
            $sources[$key] = $url;
        }

        return $sources;
    }

    public function attach(Word $word, array $sources, array $localFiles, string $batch): int
    {
        $downloaded = 0;
        $audio = $original = $word->audio ?? [];
        foreach ($sources as $variant => $source) {
            $savedBatch = $this->savedBatch($word, $variant);
            $path = self::path($word->id, $savedBatch ?? $batch, $variant);
            $disk = Storage::disk('local');
            if ($savedBatch !== null && $disk->exists($path) && $disk->size($path) > 0) {
                continue;
            }

            // These files are served through an authenticated route, outside the web root.
            $permissions = ['visibility' => 'public', 'directory_visibility' => 'public'];
            if (isset($localFiles[$variant])) {
                $stream = fopen($localFiles[$variant], 'rb');
                if ($stream === false) {
                    throw new RuntimeException("Не удалось прочитать MP3 для карточки {$word->id} ({$variant}).");
                }
                try {
                    $saved = $disk->writeStream($path, $stream, $permissions);
                } finally {
                    fclose($stream);
                }
            } else {
                $originalSource = $audio[$variant]['source'] ?? $source;
                $saved = $disk->put($path, $this->download($word->english_galaxy_id, $variant, $originalSource), $permissions);
                $downloaded++;
            }
            if (! $saved) {
                throw new RuntimeException("Не удалось сохранить MP3 для карточки {$word->id} ({$variant}).");
            }

            if ($savedBatch === null) {
                $audio[$variant] = [
                    'url' => route('personal-word-audio', [$word->id, $batch, $variant], absolute: false),
                    'source' => $source, 'attribution' => 'English Galaxy', 'license' => null, 'license_url' => null,
                ];
            }
        }
        if ($audio !== $original) {
            $word->update(['audio' => $audio]);
        }

        return $downloaded;
    }

    private function savedBatch(Word $word, string $variant): ?string
    {
        $url = $word->audio[$variant]['url'] ?? '';
        $pattern = '#^/api/personal-word-audio/'.$word->id.'/([0-9A-HJKMNP-TV-Z]{26})/'.preg_quote($variant, '#').'$#D';

        return preg_match($pattern, $url, $matches) === 1 ? $matches[1] : null;
    }

    private function download(int $id, string $variant, string $source): string
    {
        $parts = parse_url($source);
        $path = $parts['path'] ?? '';
        if (! in_array($parts['host'] ?? null, ['api-prod-englishgalaxy.e-legion.amdemo.ru', 'api-prod-englishgalaxy.proxy-galaxy.com'], true)
            || ! preg_match('#^/storage/[0-9]+/(?!\.\.?/)[A-Za-z0-9%._~()+-]+\.mp3$#iD', $path)
            || preg_match('#[/\\\\]#', rawurldecode(basename($path)))) {
            throw new RuntimeException("English Galaxy ID {$id}: неизвестный адрес дорожки {$variant}.");
        }

        try {
            $response = Http::withoutRedirecting()->connectTimeout(6)->timeout(15)->get(self::GATEWAY.$path);
        } catch (ConnectionException) {
            throw new RuntimeException("English Galaxy ID {$id}: ошибка соединения при скачивании {$variant}.");
        }

        if (! $response->ok()) {
            throw new RuntimeException("English Galaxy ID {$id}, озвучка {$variant}: HTTP {$response->status()}.");
        }
        $bytes = $response->body();
        if (strlen($bytes) < 4 || (! str_starts_with($bytes, 'ID3') && ! (ord($bytes[0]) === 0xFF && (ord($bytes[1]) & 0xE0) === 0xE0))) {
            throw new RuntimeException("English Galaxy ID {$id}: дорожка {$variant} не является MP3.");
        }

        return $bytes;
    }

    public static function directory(string $batch): string
    {
        return 'english-galaxy-recordings/'.$batch;
    }

    public static function path(int $wordId, string $batch, string $variant): string
    {
        return self::directory($batch)."/{$wordId}-{$variant}.mp3";
    }
}
