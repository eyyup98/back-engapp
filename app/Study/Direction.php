<?php

namespace App\Study;

use App\Models\Word;

enum Direction: string
{
    case EnglishToRussian = 'en_ru';
    case RussianToEnglish = 'ru_en';

    public function opposite(): self
    {
        return match ($this) {
            self::EnglishToRussian => self::RussianToEnglish,
            self::RussianToEnglish => self::EnglishToRussian,
        };
    }

    public function prompt(Word $word): string
    {
        return $this->opposite()->answer($word);
    }

    public function answerLanguage(): string
    {
        return match ($this) {
            self::EnglishToRussian => 'ru',
            self::RussianToEnglish => 'en',
        };
    }

    public function answer(Word $word): string
    {
        return match ($this) {
            self::EnglishToRussian => $word->russian,
            self::RussianToEnglish => $word->english,
        };
    }
}
