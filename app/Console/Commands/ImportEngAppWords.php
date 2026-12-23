<?php

namespace App\Console\Commands;

use App\EnglishGalaxy\CatalogSync;
use App\Models\Word;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use JsonException;
use RuntimeException;

class ImportEngAppWords extends Command
{
    protected $signature = 'engapp:words:import {file : Dictionary JSON Lines file}';

    protected $description = 'Add new English headwords to the shared EngApp dictionary';

    public function handle(): int
    {
        try {
            $words = $this->readWords((string) $this->argument('file'));
            $added = CatalogSync::lock()->block(10, function () use ($words): int {
                if (Word::shared()->withTrashed()->whereNotNull('english_galaxy_id')->exists()) {
                    throw new RuntimeException('Update the shared dictionary with english-galaxy:sync.');
                }

                return DB::transaction(fn (): int => $this->insertNewWords($words), 3);
            });
        } catch (LockTimeoutException) {
            $this->error('Another dictionary import is running.');

            return self::FAILURE;
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('%d words added, %d existing headwords kept.', $added, count($words) - $added));

        return self::SUCCESS;
    }

    private function readWords(string $path): array
    {
        if (! is_file($path) || ! is_readable($path) || ($stream = fopen($path, 'rb')) === false) {
            throw new RuntimeException('The dictionary file must be a readable JSON Lines file.');
        }

        $words = [];
        $lineNumber = 0;

        try {
            while (($line = fgets($stream)) !== false) {
                $lineNumber++;
                if (trim($line) === '') {
                    continue;
                }

                $word = $this->parseWord($line, $lineNumber);
                $headword = strtolower($word['english']);
                if (isset($words[$headword])) {
                    throw new RuntimeException("Line {$lineNumber} repeats an English headword.");
                }

                $words[$headword] = $word;
            }

            if (! feof($stream)) {
                throw new RuntimeException('The dictionary file could not be read completely.');
            }
        } finally {
            fclose($stream);
        }

        if ($words === []) {
            throw new RuntimeException('The dictionary file contains no words.');
        }

        return $words;
    }

    private function parseWord(string $line, int $lineNumber): array
    {
        try {
            $word = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Line {$lineNumber} contains invalid JSON.", previous: $exception);
        }

        if (! is_array($word) || array_is_list($word)) {
            throw new RuntimeException("Line {$lineNumber} must contain a word object.");
        }

        $validator = Validator::make($word, [
            'english' => ['required', 'string', 'max:255', 'regex:/\A[A-Za-z]+(?:[-\'][A-Za-z]+)*\z/'],
            'russian' => ['required', 'string', 'max:255', 'regex:/\p{Cyrillic}/u'],
            'ipa' => ['required', 'string', 'max:255'],
            'level' => ['required', Rule::in(Word::LEVELS)],
            'frequency_rank' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'part_of_speech' => ['required', 'string', 'max:32'],
            'topic' => ['nullable', 'string', 'max:64'],
            'alternate_answers' => ['nullable', 'array:en,ru'],
            'alternate_answers.*' => ['array', 'list'],
            'alternate_answers.*.*' => ['required', 'string', 'max:255'],
            'audio' => ['nullable', 'array:en-GB,en-US'],
            'audio.*' => ['array:url,source,license,license_url,attribution'],
            'audio.*.url' => ['required', 'url:https'],
            'audio.*.source' => ['required', 'url:https'],
            'audio.*.license' => ['required', 'string'],
            'audio.*.license_url' => ['nullable', 'url:https,http'],
            'audio.*.attribution' => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            throw new RuntimeException("Line {$lineNumber}. ".$validator->errors()->first());
        }

        return $validator->validated() + [
            'topic' => null,
            'alternate_answers' => null,
            'audio' => null,
        ];
    }

    private function insertNewWords(array $words): int
    {
        $existing = Word::shared()->pluck('english')
            ->mapWithKeys(fn (string $english): array => [strtolower($english) => true])
            ->all();
        $newWords = array_diff_key($words, $existing);
        $time = now();

        foreach (array_chunk($newWords, 250) as $chunk) {
            $rows = array_map(fn (array $word): array => (new Word($word))->getAttributes() + [
                'created_at' => $time,
                'updated_at' => $time,
            ], $chunk);

            Word::query()->insert($rows);
        }

        DB::table('word_translations')->insertUsing(
            ['word_id', 'russian', 'position'],
            DB::table('words')->select('id', 'russian')->selectRaw('0')->whereNotExists(
                fn ($query) => $query->selectRaw('1')->from('word_translations')
                    ->whereColumn('word_translations.word_id', 'words.id')->where('position', 0)
            ),
        );

        return count($newWords);
    }
}
