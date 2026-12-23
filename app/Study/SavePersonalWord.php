<?php

namespace App\Study;

use App\Models\User;
use App\Models\Word;
use Illuminate\Support\Arr;

class SavePersonalWord
{
    public static function rules(bool $partial = false): array
    {
        $text = ($partial ? 'sometimes|' : '').'required|string|max:255';

        return ['english' => $text, 'russian' => $text, 'ipa' => ['nullable', 'string', 'max:255']];
    }

    // The caller holds the user's row lock while resolving the pair.
    public function findOrCreate(User $user, array $fields): Word
    {
        $pair = Arr::only($fields, ['english', 'russian']);
        $word = $user->personalWords()->withTrashed()->where($pair)->first()
            ?? Word::shared()->where('english', $pair['english'])
                ->whereHas('translations', fn ($query) => $query->where('russian', $pair['russian']))->first()
            ?? $user->personalWords()->create($fields);

        if ($word->trashed()) {
            $word->restore();
        }

        return $word;
    }
}
