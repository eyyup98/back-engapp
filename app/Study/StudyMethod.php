<?php

namespace App\Study;

use App\Models\Word;

enum StudyMethod: string
{
    case RussianCard = 'ru_card';
    case EnglishCard = 'en_card';
    case Listening = 'listening';
    case Spelling = 'spelling';

    /** @return list<string> */
    public static function fromLegacyMode(?string $mode): array
    {
        return match ($mode) {
            'ru' => [self::RussianCard->value],
            'en' => [self::EnglishCard->value],
            default => [self::RussianCard->value, self::EnglishCard->value],
        };
    }

    public static function forCard(array $card): ?self
    {
        if (isset($card['method'])) {
            return is_string($card['method']) ? self::tryFrom($card['method']) : null;
        }
        if (isset($card['spelling'])) {
            return self::Spelling;
        }

        return match ($card['direction'] ?? null) {
            Direction::RussianToEnglish->value => self::RussianCard,
            Direction::EnglishToRussian->value => ($card['prompt'] ?? null) === '' ? self::Listening : self::EnglishCard,
            default => null,
        };
    }

    /** @param list<self> $methods
     * @return list<self>
     */
    public static function availableForWord(Word $word, array $methods): array
    {
        return array_values(array_filter($methods, fn (self $method) => $method->availableFor($word)));
    }

    public function direction(): Direction
    {
        return match ($this) {
            self::RussianCard, self::Spelling => Direction::RussianToEnglish,
            self::EnglishCard, self::Listening => Direction::EnglishToRussian,
        };
    }

    public function availableFor(Word $word): bool
    {
        return match ($this) {
            self::Listening => collect($word->audio)->contains(function ($recording): bool {
                $url = $recording['url'] ?? null;

                return is_string($url) && (str_starts_with($url, 'https://') || str_starts_with($url, '/api/personal-word-audio/'));
            }),
            self::Spelling => preg_match('/[\p{L}\p{N}]/u', $word->english) === 1,
            default => true,
        };
    }
}
