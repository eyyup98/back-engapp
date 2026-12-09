<?php

namespace App\Study;

use App\Models\StudySession;
use App\Models\User;
use App\Models\UserWordProgress;
use App\Models\Word;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use Random\Randomizer;

final class PrepareStudySession
{
    public function __construct(
        private readonly CatalogStudySelection $catalogSelection,
        private readonly Randomizer $randomizer = new Randomizer,
    ) {}

    public function preview(User $user, ?string $mode, array $reviewSettings, ?int $wordLimit, array $catalog): array
    {
        return DB::transaction(function () use ($user, $mode, $reviewSettings, $wordLimit, $catalog): array {
            $methods = $this->methods($mode, $user->resolvedStudySettings());

            return $this->catalogPlan($user, $catalog, $methods, $reviewSettings, $wordLimit)['summary'];
        });
    }

    /** @return array{session: StudySession, accent: string} */
    public function create(
        User $user,
        ?string $mode,
        array $reviewSettings,
        ?int $wordLimit = null,
        ?array $catalog = null,
        ?string $requestId = null,
    ): array {
        return DB::transaction(function () use ($user, $mode, $reviewSettings, $wordLimit, $catalog, $requestId): array {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $settings = $user->resolvedStudySettings();
            $sessionId = null;
            if ($catalog !== null && $requestId !== null) {
                // A retry after a lost response must resume the same cards, since the new words are already in study.
                $sessionId = Uuid::uuid5($requestId, json_encode([
                    'engapp:catalog-session', $user->id, $mode, $wordLimit, $reviewSettings,
                    $catalog['section'], $catalog['status'], $catalog['selected_ids'] ?? [],
                ], JSON_THROW_ON_ERROR))->toString();
                $saved = $user->studySessions()->find($sessionId);
                if ($saved !== null) {
                    return ['session' => $saved, 'accent' => $settings['accent']];
                }
            }

            $methods = $this->methods($mode, $settings);
            $progress = $user->wordProgress()->forVisibleWords($user);
            if ($catalog === null) {
                $active = $this->legacyLearningWords($user, $methods, $wordLimit);
                $learning = $this->learningTasks($active, $methods);
                $learned = (clone $progress)->whereNotNull('learned_at');
                $reviewCount = $this->reviewLimit(count($learning), $learned->count(), $reviewSettings);
                $reviews = $learned->where('next_review_at', '<=', now())
                    ->orderBy('next_review_at')->orderBy('id')->limit($reviewCount)->with('word')->get();
            } else {
                $plan = $this->catalogPlan($user, $catalog, $methods, $reviewSettings, $wordLimit);
                if ($plan['summary']['word_count'] === 0) {
                    throw ValidationException::withMessages(['words' => 'Для этого подхода нет подходящих слов. Выберите другой раздел или статус.']);
                }
                $methodCount = count($methods);
                $active = $plan['new']
                    ->concat($this->selectLearningWords($plan['learning'], $plan['learning_slots'], $methodCount))
                    ->concat($this->selectLearningWords($plan['other'], $plan['summary']['other_count'], $methodCount));
                $learning = $this->learningTasks($active, $methods);
                $reviews = $plan['reviews'];
            }

            $options = $methods === [StudyMethod::Spelling]
                ? null
                : new AnswerOptions(Word::visibleTo($user)->orderBy('frequency_rank')->orderBy('id')->get());
            $familiar = (clone $progress)->where('shown_count', '>', 0)->pluck('word_id')
                ->mapWithKeys(fn (int $id) => [$id => true])->all();
            $cards = [];
            foreach ($this->tasksWithReviews($learning, $reviews, $methods) as [$item, $method, $kind]) {
                $cards[] = $this->card(count($cards) + 1, $item, $method, $kind, $options, $familiar);
            }

            $session = $user->studySessions()->make(['mode' => $mode ?? 'methods', 'cards' => $cards]);
            if ($sessionId !== null) {
                $session->id = $sessionId;
            }
            $session->save();
            $now = now();
            foreach ($active->reject(fn (UserWordProgress $item) => $item->exists)->chunk(200) as $newWords) {
                $user->wordProgress()->insert($newWords->map(fn (UserWordProgress $item) => [
                    'user_id' => $user->id, 'word_id' => $item->word_id, 'created_at' => $now, 'updated_at' => $now,
                ])->all());
            }

            if ($mode === null && $user->study_settings === null) {
                $user->forceFill(['study_settings' => $settings])->save();
            }

            return ['session' => $session, 'accent' => $settings['accent']];
        }, attempts: 3);
    }

    /** @return list<StudyMethod> */
    private function methods(?string $mode, array $settings): array
    {
        $methods = array_map(StudyMethod::from(...), $mode === null ? $settings['methods'] : StudyMethod::fromLegacyMode($mode));
        if ($methods === []) {
            throw ValidationException::withMessages(['methods' => 'Включите хотя бы один способ обучения.']);
        }

        return $methods;
    }

    private function legacyLearningWords(User $user, array $methods, ?int $wordLimit): Collection
    {
        $activeProgress = $user->wordProgress()->forVisibleWords($user)->whereNull('learned_at')->with('word');
        $listeningOnly = $methods === [StudyMethod::Listening];
        if ($wordLimit !== null) {
            $activeProgress->leastShownFirst();
        }
        $active = $activeProgress->get();
        if ($listeningOnly) {
            $active = $active
                ->filter(fn (UserWordProgress $item) => StudyMethod::Listening->availableFor($item->word));
        }

        if ($active->isEmpty()) {
            $message = $listeningOnly
                ? 'В изучении нет слов с озвучкой. Добавьте слова с записью или включите другой способ обучения.'
                : 'Add words to study before starting a session.';
            throw ValidationException::withMessages(['words' => $message]);
        }

        if (in_array(StudyMethod::Spelling, $methods, true)) {
            [$active, $missing] = $active->partition(fn (UserWordProgress $item) => StudyMethod::Spelling->availableFor($item->word));
            if ($active->isEmpty()) {
                $missingWords = $missing->pluck('word.english')->implode(', ');
                throw ValidationException::withMessages([
                    'words' => "Для составления слова нужны буквы или цифры. Проверьте карточки $missingWords.",
                ]);
            }
        }

        return $wordLimit === null ? $active : $this->selectLearningWords($active, $wordLimit, count($methods));
    }

    private function selectLearningWords(Collection $eligible, int $slots, int $methodCount): Collection
    {
        if ($eligible->count() <= $slots) {
            return $eligible;
        }

        $randomSlots = $this->randomSlots($slots);
        if ($randomSlots === 0) {
            return $eligible->take($slots);
        }

        $ranked = $eligible->values();
        $prioritySlots = $slots - $randomSlots;
        $priority = $ranked->take($prioritySlots);
        $end = $this->randomWindowEnd($ranked, $slots, $randomSlots, $methodCount);
        $window = $ranked->slice($prioritySlots, $end - $prioritySlots)->all();
        if (count($window) === $randomSlots) {
            return $priority->concat($window);
        }

        $keys = $this->randomizer->pickArrayKeys($window, $randomSlots);

        return $priority->concat(array_intersect_key($window, array_flip($keys)));
    }

    private function randomSlots(int $slots): int
    {
        return $slots > 1 ? (int) round(1 + 0.15 * $slots, mode: PHP_ROUND_HALF_UP) : 0;
    }

    private function randomWindowEnd(Collection $ranked, int $slots, int $randomSlots, int $methodCount): int
    {
        $maxShows = $ranked[$slots - 1]->shown_count + $methodCount;
        // The first N cards already pass the cutoff. Find the end within the rest of the window.
        $lower = $slots;
        $upper = min($ranked->count(), $slots + $randomSlots);
        while ($lower < $upper) {
            $middle = intdiv($lower + $upper, 2);
            if ($ranked[$middle]->shown_count <= $maxShows) {
                $lower = $middle + 1;
            } else {
                $upper = $middle;
            }
        }

        return $lower;
    }

    private function catalogPlan(User $user, array $catalog, array $methods, array $settings, ?int $wordLimit): array
    {
        $candidates = $this->catalogSelection->candidates($user, $catalog, $methods, $wordLimit);
        $available = $candidates['new']->count() + $candidates['learning']->count() + $candidates['other']->count();
        $learningCount = min($available, $wordLimit ?? $available);
        $reviews = $candidates['reviews'];
        if ($catalog['status'] === 'all' && $reviews->isNotEmpty()) {
            $reviews = $reviews->take($this->catalogReviewLimit($candidates, $learningCount, $methods, $settings, $wordLimit));
        }

        $reviewCount = $reviews->count();
        if ($wordLimit !== null) {
            $learningCount = min($learningCount, $wordLimit - $reviewCount);
        }
        $newCount = min($learningCount, $candidates['new']->count());
        $learningSlots = min($learningCount - $newCount, $candidates['learning']->count());
        $sectionCount = $newCount + $learningSlots + $reviewCount;

        return [
            'new' => $candidates['new']->take($newCount),
            'learning' => $candidates['learning'],
            'learning_slots' => $learningSlots,
            'other' => $candidates['other'],
            'reviews' => $reviews,
            'summary' => [
                'word_count' => $learningCount + $reviewCount,
                'section_count' => $sectionCount,
                'other_count' => $learningCount - $newCount - $learningSlots,
                'new_count' => $newCount,
            ],
        ];
    }

    private function catalogReviewLimit(
        array $candidates,
        int $learningCount,
        array $methods,
        array $settings,
        ?int $wordLimit,
    ): int {
        $taskCounts = $this->minimumLearningTaskCounts($candidates, $methods, $learningCount);
        $learnedCount = $candidates['learned_count'];
        $limit = min($candidates['reviews']->count(), $this->reviewLimit($taskCounts[$learningCount], $learnedCount, $settings));
        if ($wordLimit === null) {
            return $limit;
        }

        // Reserve a slot per review and keep the normal spacing for the learning tasks that still fit.
        $limit = min($limit, $wordLimit);
        while ($limit > 0) {
            $remaining = min($wordLimit - $limit, $learningCount);
            if ($limit <= $this->reviewLimit($taskCounts[$remaining], $learnedCount, $settings)) {
                break;
            }
            $limit--;
        }

        return $limit;
    }

    /** @return list<int> Minimum tasks for each number of learning slots, starting at zero. */
    private function minimumLearningTaskCounts(array $candidates, array $methods, int $limit): array
    {
        $methodCount = count($methods);
        if (! in_array(StudyMethod::Listening, $methods, true)) {
            return array_map(fn (int $slots) => $slots * $methodCount, range(0, $limit));
        }

        $tasks = [0];
        foreach (['new', 'learning', 'other'] as $pool) {
            $words = $candidates[$pool]->values();
            $slots = min($words->count(), $limit - count($tasks) + 1);
            if ($slots === 0) {
                continue;
            }

            $recorded = [0];
            foreach ($words as $item) {
                $recorded[] = end($recorded) + (int) StudyMethod::Listening->availableFor($item->word);
            }
            $previous = end($tasks);
            for ($count = 1; $count <= $slots; $count++) {
                $randomSlots = $pool === 'new' ? 0 : $this->randomSlots($count);
                $priority = $count - $randomSlots;
                $end = $randomSlots === 0 ? $count : $this->randomWindowEnd($words, $count, $randomSlots, $methodCount);
                $silent = $end - $recorded[$end];
                // Every draw includes the recordings in the priority slots and any slots beyond the number of silent words in its range.
                $recordings = max($recorded[$priority], $count - $silent);
                $tasks[] = $previous + $count * ($methodCount - 1) + $recordings;
            }
        }

        return $tasks;
    }

    private function reviewLimit(int $learningCount, int $learnedCount, array $settings): int
    {
        return min(
            intdiv($learningCount, $settings['min_gap']),
            max(
                (int) ceil($learningCount / $settings['max_gap']),
                (int) ceil($learnedCount / $settings['horizon']),
            ),
        );
    }

    private function tasksWithReviews(array $learning, Collection $reviews, array $methods): iterable
    {
        if ($learning === []) {
            $previous = null;
            foreach ($reviews as $item) {
                $method = $this->reviewMethod($item, $methods, $previous, null);
                if ($method !== null) {
                    yield [$item, $method, 'review'];
                    $previous = $method;
                }
            }

            return;
        }

        $reviewsAfter = [];
        foreach ($reviews->values() as $index => $item) {
            $position = (int) ceil(($index + 1) * count($learning) / $reviews->count());
            $method = $this->reviewMethod($item, $methods, $learning[$position - 1][1], $learning[$position][1] ?? null);
            if ($method !== null) {
                $reviewsAfter[$position] = [$item, $method, 'review'];
            }
        }
        foreach ($learning as $index => [$item, $method]) {
            yield [$item, $method, 'learning'];
            if (isset($reviewsAfter[$index + 1])) {
                yield $reviewsAfter[$index + 1];
            }
        }
    }

    private function reviewMethod(UserWordProgress $item, array $methods, ?StudyMethod $previous, ?StudyMethod $next): ?StudyMethod
    {
        $direction = $this->reviewDirection($item);

        return collect($methods)->filter(fn (StudyMethod $method) => $method->availableFor($item->word))
            ->sortBy(fn (StudyMethod $method) => [
                (int) ($method === $previous) + (int) ($method === $next),
                $method->direction() !== $direction,
            ])->first();
    }

    /** @param Collection<int, UserWordProgress> $active */
    private function learningTasks(Collection $active, array $methods): array
    {
        if ($active->isEmpty()) {
            return [];
        }

        $words = $active->shuffle();
        $recorded = [];
        if (in_array(StudyMethod::Listening, $methods, true)) {
            $recorded = $words->filter(fn (UserWordProgress $item) => StudyMethod::Listening->availableFor($item->word))
                ->pluck('word_id')->flip()->all();
            if ($recorded === []) {
                $methods = array_values(array_filter($methods, fn (StudyMethod $method) => $method !== StudyMethod::Listening));
            } elseif ($words->count() > 1 && count($recorded) === 1 && isset($recorded[$words->last()->word_id])) {
                // Put the single word in the final round ahead of the others in the earlier rounds.
                $words->prepend($words->pop());
            }
        }

        $methodCount = count($methods);
        // Reverse the offset between rounds when a forward step would repeat the last method.
        $roundStep = ($words->count() - 1) % $methodCount === 1 ? $methodCount - 1 : 1;
        $rounds = array_fill(0, $methodCount, []);
        foreach ($words as $index => $item) {
            $round = 0;
            for ($offset = 0; $offset < $methodCount; $offset++) {
                $method = $methods[($index + $offset * $roundStep) % $methodCount];
                if ($method !== StudyMethod::Listening || isset($recorded[$item->word_id])) {
                    $rounds[$round++][] = [$item, $method];
                }
            }
        }

        return array_merge(...$rounds);
    }

    private function reviewDirection(UserWordProgress $progress): Direction
    {
        $englishToRussian = $progress->answers[Direction::EnglishToRussian->value]['incorrect'] ?? 0;
        $russianToEnglish = $progress->answers[Direction::RussianToEnglish->value]['incorrect'] ?? 0;

        return match (true) {
            $englishToRussian > $russianToEnglish => Direction::EnglishToRussian,
            $russianToEnglish > $englishToRussian => Direction::RussianToEnglish,
            default => Direction::cases()[$progress->review_step % 2],
        };
    }

    private function card(
        int $id,
        UserWordProgress $item,
        StudyMethod $method,
        string $kind,
        ?AnswerOptions $options,
        array $familiar,
    ): array {
        $direction = $method->direction();
        $card = [
            'id' => $id,
            'kind' => $kind,
            'method' => $method->value,
            'direction' => $direction->value,
            'word' => $item->word->only(['id', 'english', 'russian', 'ipa', 'level', 'audio']),
            'prompt' => $method === StudyMethod::Listening ? '' : $direction->prompt($item->word),
            'options' => $method === StudyMethod::Spelling ? [] : $options->for($item->word, $direction, $item->shown_count === 0 ? $familiar : []),
            'answer_id' => $item->word_id,
        ];
        if ($method === StudyMethod::Spelling) {
            $card['spelling'] = Spelling::make($item->word->english);
        }

        return $card;
    }
}
