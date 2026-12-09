<?php

namespace App\Study;

use App\Models\User;
use App\Models\UserWordProgress;
use App\Models\Word;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class CatalogStudySelection
{
    public function candidates(User $user, array $catalog, array $methods, ?int $wordLimit): array
    {
        ['section' => $section, 'status' => $status] = $catalog;
        $progress = $user->wordProgress()->getQuery()->forVisibleWords($user)->with('word');
        $inSection = fn (Builder $words) => $this->inSection($words, $user, $section);
        $local = $section === 'all' ? clone $progress : (clone $progress)->whereHas('word', $inSection);
        $learned = in_array($status, ['all', 'learned'], true)
            ? (clone $local)->whereNotNull('learned_at')->orderBy('next_review_at')->orderBy('id')->get()
            : collect();
        $now = now()->toImmutable();
        $isDue = fn (UserWordProgress $item) => $item->next_review_at?->lessThanOrEqualTo($now) === true;
        $canReview = fn (UserWordProgress $item) => collect($methods)
            ->contains(fn (StudyMethod $method) => $method->availableFor($item->word));

        if ($status === 'learned') {
            [$due, $later] = $learned->filter($canReview)->partition($isDue);
            $reviews = $wordLimit === null || $due->count() < $wordLimit
                ? $due->concat($this->leastRecentlyReviewed($user, $later))
                : $due;

            return [
                'new' => collect(),
                'learning' => collect(),
                'other' => collect(),
                'reviews' => $wordLimit === null ? $reviews : $reviews->take($wordLimit),
                'learned_count' => $learned->count(),
            ];
        }

        $selected = $catalog['selected_ids'] ?? [];
        $new = ($status === 'new' || ($status === 'all' && $selected !== []))
            ? $this->newWords($user, $inSection, $methods, $selected, $status === 'new')
            : collect();
        $learning = $status === 'new' ? collect() : $this->activeWords($local, $methods);
        $other = $section !== 'all' && $wordLimit !== null
            ? $this->activeWords($progress->whereDoesntHave('word', $inSection), $methods)
            : collect();

        return [
            'new' => $new,
            'learning' => $learning,
            'other' => $other,
            'reviews' => $learned->filter($isDue)->filter($canReview),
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

    private function activeWords(Builder $progress, array $methods): Collection
    {
        return $progress->whereNull('learned_at')->leastShownFirst()->get()
            ->filter(fn (UserWordProgress $item) => $this->canStudy($item->word, $methods));
    }

    private function newWords(User $user, callable $inSection, array $methods, array $selected, bool $includeUnselected): Collection
    {
        $words = Word::visibleTo($user)->whereNotIn('words.id', $user->wordProgress()->select('word_id'));
        $inSection($words);
        if (! $includeUnselected) {
            $words->whereIntegerInRaw('words.id', $selected);
        }

        $priority = array_flip($selected);

        return $words->orderByRaw('words.frequency_rank is null')->orderBy('words.frequency_rank')->orderBy('words.id')->get()
            ->filter(fn (Word $word) => $this->canStudy($word, $methods))
            ->sortBy(fn (Word $word) => $priority[$word->id] ?? count($selected))
            ->map(fn (Word $word) => $user->wordProgress()->make(['word_id' => $word->id])
                ->forceFill(['shown_count' => 0])->setRelation('word', $word))
            ->values();
    }

    private function canStudy(Word $word, array $methods): bool
    {
        if (in_array(StudyMethod::Spelling, $methods, true) && ! StudyMethod::Spelling->availableFor($word)) {
            return false;
        }

        return $methods !== [StudyMethod::Listening] || StudyMethod::Listening->availableFor($word);
    }

    private function leastRecentlyReviewed(User $user, Collection $candidates): Collection
    {
        if ($candidates->count() < 2) {
            return $candidates;
        }

        $candidateIds = $candidates->pluck('word_id')->flip();
        $lastReview = [];
        foreach (StudyHistory::presentations($user) as [$card, $presentation]) {
            $wordId = $card['word']['id'] ?? null;
            if (($card['kind'] ?? null) !== 'review' || ! $candidateIds->has($wordId)) {
                continue;
            }
            $shownAt = CarbonImmutable::parse($presentation['shown_at']);
            $lastReview[$wordId] = max($lastReview[$wordId] ?? $shownAt, $shownAt);
        }

        return $candidates->sortBy(fn (UserWordProgress $item) => [
            $lastReview[$item->word_id] ?? null, $item->learned_at, $item->word_id,
        ]);
    }
}
