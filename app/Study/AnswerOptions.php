<?php

namespace App\Study;

use App\Models\Word;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AnswerOptions
{
    /** @var array<string, list<Word>> */
    private array $byTopic = [];

    /** @var array<string, list<Word>> */
    private array $byLevel = [];

    /** @var array<string, array<string, list<Word>>> */
    private array $bySpelling = [];

    /** @param Collection<int, Word> $words */
    public function __construct(private readonly Collection $words)
    {
        foreach ($words as $word) {
            $this->byTopic[$word->part_of_speech.'|'.$word->topic][] = $word;
            $this->byLevel[$word->part_of_speech.'|'.$word->level][] = $word;

            foreach (Direction::cases() as $direction) {
                foreach ($this->spellingKeys($direction->answer($word)) as $key) {
                    $this->bySpelling[$direction->value][$key][] = $word;
                }
            }
        }
    }

    /**
     * @param  array<int, bool>  $familiar
     * @return list<array{id: int, text: string}>
     */
    public function for(Word $word, Direction $direction, array $familiar = []): array
    {
        $answer = $direction->answer($word);
        $language = $direction->answerLanguage();
        $prompt = $this->normalize($direction->prompt($word));
        $answerKey = $this->normalize($answer);
        $excluded = array_fill_keys([
            $answerKey,
            ...($direction === Direction::EnglishToRussian ? array_map($this->normalize(...), $word->translations->pluck('russian')->all()) : []),
            ...array_map($this->normalize(...), $word->alternate_answers[$language] ?? []),
        ], true);
        $options = [['id' => $word->id, 'text' => $answer]];

        $append = function (iterable $candidates, int $limit) use ($word, $direction, $language, $answerKey, $prompt, &$excluded, &$options): void {
            foreach ($candidates as $candidate) {
                if (count($options) >= $limit) {
                    break;
                }

                $text = $direction->answer($candidate);
                $key = $this->normalize($text);
                $alternates = array_map($this->normalize(...), $candidate->alternate_answers[$language] ?? []);
                $candidateTranslations = array_map($this->normalize(...), $candidate->translations->pluck('russian')->all());
                if ($candidate->id === $word->id || isset($excluded[$key])
                    || $this->normalize($direction->prompt($candidate)) === $prompt
                    || ($direction === Direction::RussianToEnglish && in_array($prompt, $candidateTranslations, true))
                    || ($direction === Direction::EnglishToRussian && array_intersect($candidateTranslations, array_keys($excluded)) !== [])
                    || in_array($answerKey, $alternates, true)) {
                    continue;
                }

                $options[] = ['id' => $candidate->id, 'text' => $text];
                $excluded[$key] = true;
            }
        };

        if ($word->topic !== null) {
            $append($this->ordered($this->byTopic[$word->part_of_speech.'|'.$word->topic], $familiar), 3);
        }

        $answerSpelling = Str::ascii($answerKey);
        $spelling = collect($this->spellingKeys($answer))
            ->flatMap(fn (string $key) => $this->bySpelling[$direction->value][$key] ?? [])
            ->unique('id')
            ->filter(fn (Word $candidate) => $candidate->part_of_speech === $word->part_of_speech
                && levenshtein($answerSpelling, Str::ascii($this->normalize($direction->answer($candidate)))) <= 2)
            ->values()
            ->all();
        $append($this->ordered($spelling, $familiar), count($options) + 1);
        $append($this->ordered($this->byLevel[$word->part_of_speech.'|'.$word->level], $familiar), 5);
        if (count($options) < 5) {
            $append($this->ordered($this->words->all(), $familiar), 5);
        }

        if (count($options) < 5) {
            throw ValidationException::withMessages(['words' => "The dictionary needs four different distractors for {$word->english}."]);
        }

        return Arr::shuffle($options);
    }

    /** @return list<Word> */
    private function ordered(array $words, array $familiar): array
    {
        return collect($words)->shuffle()
            ->sortByDesc(fn (Word $word) => isset($familiar[$word->id]))
            ->values()
            ->all();
    }

    /** @return list<string> */
    private function spellingKeys(string $text): array
    {
        $spelling = Str::ascii($this->normalize($text));

        return array_values(array_unique([substr($spelling, 0, 2), substr($spelling, -2)]));
    }

    private function normalize(string $text): string
    {
        return Str::lower(Str::squish($text));
    }
}
