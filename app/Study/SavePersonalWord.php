<?php

namespace App\Study;

use App\Models\User;
use App\Models\UserWordProgress;
use App\Models\Word;
use Illuminate\Support\Arr;

class SavePersonalWord
{
    public static function rules(bool $partial = false): array
    {
        $text = ($partial ? 'sometimes|' : '').'required|string|max:255';

        return ['english' => $text, 'russian' => $text, 'ipa' => ['nullable', 'string', 'max:255']];
    }

    public function findMatching(User $user, array $fields): ?Word
    {
        $pair = Arr::only($fields, ['english', 'russian']);

        return $user->personalWords()->withTrashed()->where($pair)->first()
            ?? Word::shared()->where($pair)->first();
    }

    // Both callers hold the user's row lock while resolving the pair and adding progress.
    public function findOrCreate(User $user, array $fields): Word
    {
        return $this->findMatching($user, $fields) ?? $user->personalWords()->create($fields);
    }

    public function addToStudy(User $user, Word $word): UserWordProgress
    {
        if ($word->trashed()) {
            $word->restore();
        }

        return $user->wordProgress()->firstOrCreate(['word_id' => $word->id]);
    }
}
