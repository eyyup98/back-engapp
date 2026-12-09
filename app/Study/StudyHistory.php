<?php

namespace App\Study;

use App\Models\User;

final class StudyHistory
{
    /** @return iterable<array{0: array, 1: array}> */
    public static function presentations(User $user): iterable
    {
        $sessions = $user->studySessions()->whereNotNull('completed_at')->whereNotNull('history')->select('id', 'cards', 'history');
        foreach ($sessions->lazyById(25) as $session) {
            $cards = array_column($session->cards, null, 'id');
            foreach ($session->history['presentations'] ?? [] as $presentation) {
                $card = $cards[$presentation['card_id']] ?? null;
                if ($card !== null) {
                    yield [$card, $presentation];
                }
            }
        }
    }
}
