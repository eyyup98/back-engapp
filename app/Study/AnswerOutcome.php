<?php

namespace App\Study;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

enum AnswerOutcome: string
{
    case Correct = 'correct';
    case Incorrect = 'incorrect';
    case Hinted = 'hinted';

    public static function forPresentation(array $card, array $presentation, string $field = 'presentation'): ?self
    {
        $answer = $presentation['answer'] ?? null;
        if ($answer === null) {
            return null;
        }

        $revealedAt = $presentation['revealed_at'] ?? null;

        return match (true) {
            ! self::isCorrect($card, $answer, $field) => self::Incorrect,
            $revealedAt !== null && CarbonImmutable::parse($revealedAt)->lessThanOrEqualTo($answer['at']) => self::Hinted,
            default => self::Correct,
        };
    }

    private static function isCorrect(array $card, array $answer, string $field): bool
    {
        if (isset($card['spelling'])) {
            $text = isset($answer['tile_ids']) && ! isset($answer['option_id'])
                ? Spelling::assemble($card['spelling'], $answer['tile_ids']) : null;
            if ($text === null) {
                throw ValidationException::withMessages([$field.'.answer.tile_ids' => 'Use each tile from this card once.']);
            }

            return $text === $card['word']['english'];
        }

        $option = $answer['option_id'] ?? null;
        if (isset($answer['tile_ids']) || ! in_array($option, array_column($card['options'], 'id'), true)) {
            throw ValidationException::withMessages([$field.'.answer.option_id' => 'The answer does not belong to this card.']);
        }

        return $option === $card['answer_id'];
    }
}
