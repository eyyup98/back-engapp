<?php

namespace App\EnglishGalaxy;

use App\Models\User;
use App\Study\SavePersonalWord;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class WordImporter
{
    public const TABLE = 'english_galaxy_word_links';

    public function __construct(private Recordings $recordings) {}

    public function preview(User $user, array $words, ?string $audioDirectory = null): int
    {
        $knownIds = Schema::hasTable(self::TABLE) ? $this->knownIds($user) : [];
        $localFiles = $audioDirectory === null ? null : $this->recordings->indexDirectory($audioDirectory);

        return count($this->pending($user, $words, $knownIds, $localFiles));
    }

    public function apply(User $user, array $words, ?string $audioDirectory = null): int
    {
        $localFiles = $audioDirectory === null ? null : $this->recordings->indexDirectory($audioDirectory);
        $batch = (string) Str::ulid();
        try {
            return DB::transaction(function () use ($user, $words, $localFiles, $batch): int {
                $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
                $pending = $this->pending($lockedUser, $words, $this->knownIds($lockedUser), $localFiles);

                foreach ($pending as $id => $entry) {
                    try {
                        $word = $lockedUser->personalWords()->create($entry['fields']);
                    } catch (UniqueConstraintViolationException $error) {
                        throw new RuntimeException("English Galaxy ID {$id} совпадает с другой личной карточкой.", previous: $error);
                    }
                    $this->recordings->attach($word, $entry['sources'], $entry['local_files'], $batch);
                    DB::table(self::TABLE)->insert([
                        'user_id' => $lockedUser->id, 'english_galaxy_id' => $id, 'word_id' => $word->id,
                    ]);
                }

                return count($pending);
            });
        } catch (Throwable $failure) {
            if ($localFiles !== null) {
                Storage::disk('local')->deleteDirectory(Recordings::directory($batch));
            }

            throw $failure;
        }
    }

    private function knownIds(User $user): array
    {
        return array_fill_keys(DB::table(self::TABLE)->where('user_id', $user->id)->pluck('english_galaxy_id')->all(), true);
    }

    private function pending(User $user, array $words, array $knownIds, ?array $localFiles): array
    {
        $pending = $pairs = [];
        foreach ($words as $word) {
            $id = $word['id'];
            if (isset($knownIds[$id])) {
                continue;
            }

            $ipa = trim($word['transcription'] ?? '');
            $validator = Validator::make([
                'english' => trim($word['word']), 'russian' => trim($word['translation']), 'ipa' => $ipa === '' ? null : $ipa,
            ], SavePersonalWord::rules());
            if ($validator->fails()) {
                $field = $validator->errors()->keys()[0];
                throw new RuntimeException("Карточка English Galaxy {$id}: поле {$field} не подходит для импорта в EngApp.");
            }
            $fields = $validator->validated();
            $pair = ['english' => $fields['english'], 'russian' => $fields['russian']];
            $key = serialize($pair);
            if (isset($pairs[$key]) || $user->personalWords()->withTrashed()->where($pair)->exists()) {
                throw new RuntimeException("English Galaxy ID {$id} совпадает с другой личной карточкой.");
            }
            $pairs[$key] = true;

            $sources = $this->recordings->sources($id, $word['audio'] ?? []);
            $paths = $localFiles === null ? null : ($localFiles[$id] ?? []);
            if ($paths !== null && array_diff_key($sources, $paths) !== []) {
                $missing = implode(', ', array_keys(array_diff_key($sources, $paths)));
                throw new RuntimeException("English Galaxy ID {$id}: отсутствуют MP3 ({$missing}).");
            }
            $pending[$id] = ['fields' => $fields, 'sources' => $sources, 'local_files' => $paths];
        }

        return $pending;
    }
}
