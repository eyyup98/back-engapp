<?php

namespace App\EnglishGalaxy;

use App\Models\Word;
use App\Study\SavePersonalWord;
use Illuminate\Cache\DatabaseLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class WordImporter
{
    public const LEGACY_LINKS = 'english_galaxy_word_links';

    public function __construct(private Recordings $recordings) {}

    public function countNew(array $words): int
    {
        $ids = array_column($words, 'id');

        return count($ids) - Word::shared()->withTrashed()->whereIn('english_galaxy_id', $ids)->count();
    }

    public function transferRequired(): bool
    {
        return DB::table(self::LEGACY_LINKS.' as links')->join('words', 'words.id', '=', 'links.word_id')
            ->where(function ($query) {
                $query->whereNotNull('words.owner_id')->orWhereNull('words.english_galaxy_id')
                    ->orWhereColumn('words.english_galaxy_id', '!=', 'links.english_galaxy_id');
            })->exists();
    }

    public function apply(array $words, ?string $audioDirectory, DatabaseLock $lock): array
    {
        if ($this->transferRequired()) {
            throw new RuntimeException('Сначала завершите разовый перенос каталога English Galaxy.');
        }

        $paths = $audioDirectory === null ? [] : $this->recordings->indexDirectory($audioDirectory);
        $batch = (string) Str::ulid();
        try {
            return DB::transaction(function () use ($words, $paths, $batch, $lock): array {
                $known = Word::shared()->withTrashed()->whereIn('english_galaxy_id', array_column($words, 'id'))
                    ->get()->keyBy('english_galaxy_id');
                $added = $downloaded = 0;
                foreach ($words as $entry) {
                    if (! $lock->isOwnedByCurrentProcess()) {
                        throw new RuntimeException('Истекло время обновления словаря.');
                    }
                    $id = (int) $entry['id'];
                    $word = $known->get($id);
                    if ($word === null) {
                        $word = $this->create($entry);
                        $added++;
                    }
                    if (! $word->trashed()) {
                        $sources = $this->recordings->sources($id, $entry['audio'] ?? []);
                        $downloaded += $this->recordings->attach($word, $sources, $paths[$id] ?? [], $batch);
                    }
                }

                if (! $lock->isOwnedByCurrentProcess()) {
                    throw new RuntimeException('Истекло время обновления словаря.');
                }

                return ['added' => $added, 'downloaded_tracks' => $downloaded];
            });
        } catch (Throwable $failure) {
            Storage::disk('local')->deleteDirectory(Recordings::directory($batch));

            throw $failure;
        }
    }

    private function create(array $entry): Word
    {
        $id = (int) $entry['id'];
        $level = DictionaryExport::level($entry['level'] ?? null);
        if ($level === null) {
            throw new RuntimeException("English Galaxy ID {$id}: отсутствует исходный уровень.");
        }

        $ipa = trim($entry['transcription'] ?? '');
        $validator = Validator::make([
            'english' => trim($entry['word']),
            'russian' => trim($entry['translation']),
            'ipa' => $ipa === '' ? null : $ipa,
        ], SavePersonalWord::rules());
        if ($validator->fails()) {
            $field = $validator->errors()->keys()[0];
            throw new RuntimeException("Карточка English Galaxy {$id}: поле {$field} не подходит для импорта в EngApp.");
        }

        $word = new Word($validator->validated() + ['level' => Word::LEVELS[$level - 1]]);
        $word->english_galaxy_id = $id;
        $word->save();

        return $word;
    }
}
