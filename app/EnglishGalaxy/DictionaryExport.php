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

    private const CSV_HEADER = ['english_galaxy_id', 'english', 'russian', 'ipa', 'translations', 'isFavorite', 'studyProgress', 'repeated'];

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

        $csv = fopen($path, 'rb');
        if ($csv === false) {
            throw new RuntimeException('Не удалось открыть words.csv.');
        }
        $words = [];
        try {
            if (fgetcsv($csv, escape: '') !== self::CSV_HEADER) {
                throw new RuntimeException('Неожиданные колонки в words.csv.');
            }
            while (($row = fgetcsv($csv, escape: '')) !== false) {
                if (count($row) !== count(self::CSV_HEADER)) {
                    throw new RuntimeException('Неверное количество колонок в words.csv.');
                }
                $row = array_combine(self::CSV_HEADER, $row);
                $id = filter_var($row['english_galaxy_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $card = $tracksById[$id] ?? null;
                if ($id === false || $card === null || $card['word'] !== $row['english']
                    || ! in_array($row['isFavorite'], ['0', '1'], true)) {
                    throw new RuntimeException('Выгрузки слов и аудио расходятся или содержат повторяющийся ID.');
                }

                $words[] = [
                    'id' => $id,
                    'word' => $row['english'],
                    'translation' => $row['russian'],
                    'transcription' => $row['ipa'],
                    'isFavorite' => (int) $row['isFavorite'],
                    'audio' => $card['audio'],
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

    public function save(array $words): string
    {
        $directory = 'english-galaxy/'.now()->format('Ymd-His').'-'.Str::ulid();
        $disk = Storage::disk('local');
        $csv = fopen('php://temp', 'w+b');
        if ($csv === false) {
            throw new RuntimeException('Не удалось подготовить CSV.');
        }

        try {
            $this->writeRow($csv, self::CSV_HEADER);
            $audio = $favorites = [];
            foreach ($words as $word) {
                $this->writeRow($csv, [
                    $word['id'], $word['word'], $word['translation'], $word['transcription'] ?? null,
                    json_encode($word['translations'] ?? [], self::JSON_FLAGS), (int) $word['isFavorite'],
                    $word['studyProgress'] ?? null, $word['repeated'] ?? null,
                ]);

                $recordings = array_map(fn (array $track): array => Arr::only($track, ['url', 'accent', 'gender']), $word['audio'] ?? []);
                $entry = ['id' => $word['id'], 'word' => $word['word'], 'audio' => $recordings];
                $audio[] = $entry;
                if ($word['isFavorite']) {
                    $favorites[] = $entry;
                }
            }

            rewind($csv);
            $visibility = ['visibility' => 'private'];
            if (! $disk->writeStream("{$directory}/words.csv", $csv, $visibility)
                || ! $disk->put("{$directory}/audio.json", json_encode($audio, self::JSON_FLAGS | JSON_PRETTY_PRINT)."\n", $visibility)
                || ! $disk->put("{$directory}/favorite-audio.json", json_encode($favorites, self::JSON_FLAGS | JSON_PRETTY_PRINT)."\n", $visibility)) {
                throw new RuntimeException('Не удалось сохранить выгрузку в storage/app/private.');
            }
        } catch (Throwable $failure) {
            $disk->deleteDirectory($directory);

            throw $failure;
        } finally {
            fclose($csv);
        }

        return $directory;
    }

    private function writeRow($stream, array $fields): void
    {
        if (fputcsv($stream, $fields, escape: '') === false) {
            throw new RuntimeException('Не удалось записать строку CSV.');
        }
    }
}
