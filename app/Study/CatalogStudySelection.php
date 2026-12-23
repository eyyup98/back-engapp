<?php

namespace App\Study;

use App\Models\User;
use App\Models\UserWordProgress;
use App\Models\Word;
use App\Models\WordTranslation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class CatalogStudySelection
{
    public function candidates(User $user, array $catalog, array $methods, ?int $wordLimit): array
    {
        ['section' => $section, 'status' => $status] = $catalog;
        $progress = $user->wordProgress()->getQuery()->forVisibleWords($user)->with(['word.translations', 'translation']);
        $selected = $catalog['selected_ids'] ?? [];
        $selectedTranslations = $catalog['selected_translation_ids'] ?? [];
        $inSection = fn (Builder $words) => $this->inSection($words, $user, $section);
        $local = $section === 'all' ? clone $progress : (clone $progress)->whereHas('word', $inSection);
        $learned = in_array($status, ['all', 'learned'], true)
            ? (clone $local)->whereNotNull('learned_at')->orderBy('next_review_at')->orderBy('id')->get()
            : collect();
        $now = now()->toImmutable();
        $isDue = fn (UserWordProgress $item) => $item->next_review_at?->lessThanOrEqualTo($now) === true;
        $canReview = fn (UserWordProgress $item) => $this->canStudy($item->word, $methods);

        if ($status === 'learned') {
            [$due, $later] = $learned->filter($canReview)->partition($isDue);
            $priority = array_flip($selectedTranslations);
            $reviews = $due->concat($this->leastRecentlyReviewed($user, $later))
                ->sortBy(fn (UserWordProgress $item) => $priority[$item->translation_id] ?? count($priority))
                ->unique('word_id')->values();

            return [
                'new' => collect(),
                'learning' => collect(),
                'other' => collect(),
                'reviews' => $wordLimit === null ? $reviews : $reviews->take($wordLimit),
                'learned_count' => $learned->count(),
            ];
        }

        $new = ($status === 'new' || ($status === 'all' && ($selected !== [] || $selectedTranslations !== [])))
            ? $this->newWords($user, $inSection, $methods, $selected, $selectedTranslations, $status === 'new')
            : collect();
        $learning = $status === 'new' ? collect() : $this->activeWords($local, $methods, $selectedTranslations);
        $other = $section !== 'all' && $wordLimit !== null
            ? $this->activeWords($progress->whereDoesntHave('word', $inSection), $methods, [])
            : collect();

        return [
            'new' => $new,
            'learning' => $learning,
            'other' => $other,
            'reviews' => $learned->filter($isDue)->filter($canReview)->unique('word_id')->values(),
            'learned_count' => $learned->count(),
        ];
    }

    private function inSection(Builder $words, User $user, string $section): Builder
    {
        return match ($section) {
            'all' => $words,
            'mine' => $words->where('words.owner_id', $user->id),
            default => $words->shared()->where('words.level', $section),
        };
    }

    private function activeWords(Builder $progress, array $methods, array $selected): Collection
    {
        $priority = array_flip($selected);

        return $progress->whereNull('learned_at')->leastShownFirst()->get()
            ->filter(fn (UserWordProgress $item) => $this->canStudy($item->word, $methods))
            ->sortBy(fn (UserWordProgress $item) => $priority[$item->translation_id] ?? count($priority))
            ->unique('word_id')->values();
    }

    private function newWords(User $user, callable $inSection, array $methods, array $selected, array $selectedTranslations, bool $includeUnselected): Collection
    {
        $words = Word::visibleTo($user);
        $inSection($words);
        $translations = WordTranslation::query()->whereIn('word_id', $words->select('words.id'))
            ->whereNotIn('id', $user->wordProgress()->select('translation_id'))->with('word.translations');
        $primary = WordTranslation::where('position', 0)->whereIntegerInRaw('word_id', $selected)->pluck('id', 'word_id');
        $selectedTranslations = array_values(array_unique([...$selectedTranslations, ...array_filter(array_map(
            fn (int $id) => $primary->get($id), $selected,
        ))]));
        if (! $includeUnselected) {
            $translations->whereIntegerInRaw('id', $selectedTranslations);
        }

        $priority = array_flip($selectedTranslations);

        return $translations->get()
            ->filter(fn (WordTranslation $translation) => $this->canStudy($translation->word, $methods))
            ->sortBy(fn (WordTranslation $translation) => [
                $priority[$translation->id] ?? count($priority),
                $translation->position,
                $translation->word->frequency_rank === null,
                $translation->word->frequency_rank,
                $translation->word_id,
            ])
            ->unique('word_id')
            ->map(fn (WordTranslation $translation) => $user->wordProgress()->make([
                'word_id' => $translation->word_id, 'translation_id' => $translation->id,
            ])->forceFill(['shown_count' => 0])->setRelation('word', $translation->word)->setRelation('translation', $translation))
            ->values();
    }

    private function canStudy(Word $word, array $methods): bool
    {
        return StudyMethod::availableForWord($word, $methods) !== [];
    }

    private function leastRecentlyReviewed(User $user, Collection $candidates): Collection
    {
        if ($candidates->count() < 2) {
            return $candidates;
        }

        $candidateIds = $candidates->pluck('translation_id')->flip();
        $lastReview = [];
        foreach (StudyHistory::presentations($user) as [$card, $presentation]) {
            $translationId = $card['translation_id'] ?? null;
            if (($card['kind'] ?? null) !== 'review' || ! $candidateIds->has($translationId)) {
                continue;
            }
            $shownAt = CarbonImmutable::parse($presentation['shown_at']);
            $lastReview[$translationId] = max($lastReview[$translationId] ?? $shownAt, $shownAt);
        }

        return $candidates->sortBy(fn (UserWordProgress $item) => [
            $lastReview[$item->translation_id] ?? null, $item->learned_at, $item->word_id, $item->translation_id,
        ]);
    }
}
