<?php

namespace App\EnglishGalaxy;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class DictionaryExport
{
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    private const LEGACY_HEADER = ['english_galaxy_id', 'english', 'russian', 'ipa', 'translations', 'isFavorite', 'studyProgress', 'repeated'];

    private const CSV_HEADER = ['english_galaxy_id', 'english', 'russian', 'ipa', 'translations', 'studyProgress', 'repeated', 'level'];

    private const SNAPSHOTS = 'english-galaxy/snapshots';

    public function read(string $directory): array
    {
        $manifest = $directory.'/audio.json';
        $path = $directory.'/words.csv';
        if (! is_file($manifest) || ! is_file($path) || ! is_readable($manifest) || ! is_readable($path)) {
            throw new RuntimeException('В каталоге выгрузки нужны читаемые words.csv и audio.json.');
        }

        $json = file_get_contents($manifest);
        if ($json === false) {
            throw new RuntimeException('Не удалось прочитать audio.json.');
        }
        $audio = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($audio) || ! array_is_list($audio)) {
            throw new RuntimeException('Ожидается список карточек в audio.json.');
        }

        $tracksById = [];
        foreach ($audio as $card) {
            if (! is_array($card)) {
                throw new RuntimeException('В audio.json есть неверная карточка.');
            }
            $id = filter_var($card['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || isset($tracksById[$id]) || ! is_string($card['word'] ?? null)
                || ! is_array($card['audio'] ?? null) || ! array_is_list($card['audio'])) {
                throw new RuntimeException('В audio.json есть неверная карточка или повторяющийся ID.');
            }
            $tracksById[$id] = $card;
        }

        $images = $this->imageSources($directory);
        $csv = fopen($path, 'rb');
        if ($csv === false) {
            throw new RuntimeException('Не удалось открыть words.csv.');
        }
        $words = [];
        try {
            $header = fgetcsv($csv, escape: '');
            if ($header !== self::CSV_HEADER && $header !== self::LEGACY_HEADER) {
                throw new RuntimeException('Неожиданные колонки в words.csv.');
            }
            while (($row = fgetcsv($csv, escape: '')) !== false) {
                if (count($row) !== count($header)) {
                    throw new RuntimeException('Неверное количество колонок в words.csv.');
                }
                $row = array_combine($header, $row);
                $id = filter_var($row['english_galaxy_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $card = $tracksById[$id] ?? null;
                if ($id === false || $card === null || $card['word'] !== $row['english']) {
                    throw new RuntimeException('Выгрузки слов и аудио расходятся или содержат повторяющийся ID.');
                }

                $words[] = [
                    'id' => $id,
                    'word' => $row['english'],
                    'translation' => $row['russian'],
                    'transcription' => $row['ipa'],
                    'level' => $row['level'] ?? null,
                    'audio' => $card['audio'],
                    'image' => $images[$id] ?? null,
                ];
                unset($tracksById[$id]);
            }
            if (! feof($csv)) {
                throw new RuntimeException('Не удалось дочитать words.csv.');
            }
        } finally {
            fclose($csv);
        }

        if ($tracksById !== []) {
            throw new RuntimeException('В audio.json остались карточки без строки в words.csv.');
        }

        return $words;
    }

    public function imageSources(string $directory): array
    {
        $sources = [];
        foreach (glob($directory.'/pages/*.json') ?: [] as $path) {
            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new RuntimeException('Не удалось прочитать оригинал страницы снимка.');
            }
            $words = json_decode($contents, true, flags: JSON_THROW_ON_ERROR)['words'] ?? null;
            if (! is_array($words) || ! array_is_list($words)) {
                throw new RuntimeException('В оригинале страницы снимка отсутствует список слов.');
            }
            foreach ($words as $word) {
                $id = filter_var($word['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false || array_key_exists($id, $sources)) {
                    throw new RuntimeException('В оригиналах снимка есть неверный или повторяющийся ID.');
                }
                $sources[$id] = $word['image'] ?? null;
            }
        }

        return $sources;
    }

    public function savedImageSources(): array
    {
        $sources = [];
        foreach ($this->snapshots() as $snapshot) {
            $sources += $this->imageSources(Storage::disk('local')->path($snapshot));
        }

        return $sources;
    }

    public function levels(string $path): array
    {
        if (is_dir($path)) {
            $path .= '/levels.json';
        }
        if (! is_file($path) || ! is_readable($path) || ($contents = file_get_contents($path)) === false) {
            throw new RuntimeException('Файл с уровнями недоступен.');
        }
        $data = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        $rows = $data['words'] ?? $data;

        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('Ожидается список записей с полями id и level.');
        }

        $levels = [];
        foreach ($rows as $row) {
            $id = filter_var($row['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $level = self::level($row['level'] ?? null);
            if ($id === false || $level === null || isset($levels[$id])) {
                throw new RuntimeException('В данных уровней есть неверная запись или повторяющийся ID.');
            }
            $levels[$id] = $level;
        }

        return $levels;
    }

    public static function level(mixed $value): ?int
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }
        $level = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 7]]);

        return $level === false ? null : $level;
    }

    public function save(array $words, array $pages): string
    {
        $name = now()->format('Ymd-His').'-'.Str::ulid();
        $directory = self::SNAPSHOTS.'/'.$name;
        $pending = self::SNAPSHOTS.'/.pending-'.$name;
        $disk = Storage::disk('local');
        $csv = fopen('php://temp', 'w+b');
        if ($csv === false) {
            throw new RuntimeException('Не удалось подготовить CSV.');
        }

        try {
            $this->writeRow($csv, self::CSV_HEADER);
            $audio = $levels = [];
            foreach ($words as $word) {
                $level = self::level($word['level'] ?? null);
                $this->writeRow($csv, [
                    $word['id'], $word['word'], $word['translation'], $word['transcription'] ?? null,
                    json_encode($word['translations'] ?? [], self::JSON_FLAGS),
                    $word['studyProgress'] ?? null, $word['repeated'] ?? null, $level,
                ]);

                $recordings = array_map(fn (array $track): array => Arr::only($track, ['url', 'accent', 'gender']), $word['audio'] ?? []);
                $audio[] = ['id' => $word['id'], 'word' => $word['word'], 'audio' => $recordings];
                if ($level !== null) {
                    $levels[] = ['id' => $word['id'], 'level' => $level];
                }
            }

            rewind($csv);
            $visibility = ['visibility' => 'private'];
            foreach ($pages as $page => $body) {
                if (! $disk->put(sprintf('%s/pages/%03d.json', $pending, $page), $body, $visibility)) {
                    throw new RuntimeException("Не удалось сохранить страницу {$page} снимка.");
                }
            }
            if (! $disk->writeStream("{$pending}/words.csv", $csv, $visibility)
                || ! $disk->put("{$pending}/audio.json", json_encode($audio, self::JSON_FLAGS | JSON_PRETTY_PRINT)."\n", $visibility)
                || ! $disk->put("{$pending}/levels.json", json_encode($levels, self::JSON_FLAGS | JSON_PRETTY_PRINT)."\n", $visibility)
                || ! $disk->move($pending, $directory)) {
                throw new RuntimeException('Не удалось сохранить выгрузку в storage/app/private.');
            }
        } catch (Throwable $failure) {
            $disk->deleteDirectory($pending);

            throw $failure;
        } finally {
            fclose($csv);
        }

        foreach (array_slice($this->snapshots(), 5) as $oldest) {
            if (! $disk->deleteDirectory($oldest)) {
                throw new RuntimeException('Снимок сохранён. Не удалось удалить предыдущий снимок.');
            }
        }

        return $directory;
    }

    private function snapshots(): array
    {
        $snapshots = array_filter(Storage::disk('local')->directories(self::SNAPSHOTS), fn (string $path): bool => preg_match('/^\d{8}-\d{6}-[0-9A-HJKMNP-TV-Z]{26}$/D', basename($path)) === 1);
        rsort($snapshots, SORT_STRING);

        return $snapshots;
    }

    private function writeRow($stream, array $fields): void
    {
        if (fputcsv($stream, $fields, escape: '') === false) {
            throw new RuntimeException('Не удалось записать строку CSV.');
        }
    }
}
