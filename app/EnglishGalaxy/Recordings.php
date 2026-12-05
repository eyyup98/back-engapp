<?php

namespace App\EnglishGalaxy;

use App\Models\Word;
use FilesystemIterator;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class Recordings
{
    public const VARIANT_PATTERN = '(?:en-US|en-GB|unknown)(?:-[0-9]+)?';

    private const ACCENTS = ['en-am' => 'en-US', 'en-br' => 'en-GB'];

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

    public function attach(Word $word, array $sources, ?array $localFiles, string $batch): void
    {
        if ($sources === []) {
            return;
        }

        $audio = [];
        foreach ($sources as $variant => $source) {
            $url = $source;
            if ($localFiles !== null) {
                $stream = fopen($localFiles[$variant], 'rb');
                if ($stream === false) {
                    throw new RuntimeException("Не удалось прочитать MP3 для карточки {$word->id} ({$variant}).");
                }
                try {
                    // PHP-FPM must be able to read files written by the CLI. This disk is outside the web root.
                    if (! Storage::disk('local')->writeStream(self::path($word->id, $batch, $variant), $stream, [
                        'visibility' => 'public', 'directory_visibility' => 'public',
                    ])) {
                        throw new RuntimeException("Не удалось сохранить MP3 для карточки {$word->id} ({$variant}).");
                    }
                } finally {
                    fclose($stream);
                }
                $url = route('personal-word-audio', [$word->id, $batch, $variant], absolute: false);
            }
            $audio[$variant] = [
                'url' => $url, 'source' => $source, 'attribution' => 'English Galaxy', 'license' => null, 'license_url' => null,
            ];
        }

        $word->update(['audio' => $audio]);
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
