<?php

namespace App\Study;

use App\Models\StudySession;
use App\Models\User;
use App\Models\WordTranslation;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class StudyHistory
{
    /** @return iterable<array{0: array, 1: array}> */
    public static function presentations(User $user): iterable
    {
        $primary = self::primaryTranslationIds();
        foreach (self::completedSessions($user)->lazyById(25) as $session) {
            yield from self::sessionPresentations($session, $primary);
        }
    }

    /** @return array<int, true>|null Translation IDs from recent sessions, or null until enough sessions have recorded a show. */
    public static function recentTranslationIds(User $user, int $sessionCount): ?array
    {
        $primary = self::primaryTranslationIds();
        $sessions = self::completedSessions($user)->whereJsonLength('history->presentations', '>', 0)
            ->latest('completed_at')->orderByDesc('id');
        $recentTranslations = [];
        $sessionsWithShows = 0;
        foreach ($sessions->lazy($sessionCount) as $session) {
            $hasShows = false;
            foreach (self::sessionPresentations($session, $primary) as [$card, $presentation]) {
                if (isset($presentation['shown_at'], $card['translation_id'])) {
                    $recentTranslations[$card['translation_id']] = true;
                    $hasShows = true;
                }
            }
            if ($hasShows && ++$sessionsWithShows === $sessionCount) {
                return $recentTranslations;
            }
        }

        return null;
    }

    public static function primaryTranslationIds(): array
    {
        return WordTranslation::where('position', 0)
            ->pluck('id', 'word_id')->all();
    }

    private static function completedSessions(User $user): HasMany
    {
        return $user->studySessions()->whereNotNull('completed_at')->whereNotNull('history')->select('id', 'cards', 'history');
    }

    /** @return iterable<array{0: array, 1: array}> */
    private static function sessionPresentations(StudySession $session, array $primary): iterable
    {
        $cards = array_column($session->cards, null, 'id');
        foreach ($session->history['presentations'] ?? [] as $presentation) {
            $card = $cards[$presentation['card_id']] ?? null;
            if ($card !== null) {
                $card['translation_id'] ??= $primary[$card['word']['id'] ?? null] ?? null;
                yield [$card, $presentation];
            }
        }
    }
}
