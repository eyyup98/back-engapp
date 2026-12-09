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
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

final class PrepareStudySession
{
    public function __construct(
        private readonly CatalogStudySelection $catalogSelection,
        private readonly SingleStudyTasks $singleStudyTasks,
        private readonly Randomizer $randomizer = new Randomizer,
    ) {}

    public function preview(User $user, ?string $mode, array $reviewSettings, ?int $wordLimit, array $catalog, ?string $requestId = null): array
    {
        return DB::transaction(function () use ($user, $mode, $reviewSettings, $wordLimit, $catalog, $requestId): array {
            $settings = $user->resolvedStudySettings();
            $methods = $this->methods($mode, $settings);
            $randomizer = $this->catalogRandomizer($user, $requestId) ?? new Randomizer;

            return $this->catalogPlan($user, $catalog, $methods, TasksPerWord::from($settings['tasks_per_word']), $reviewSettings, $wordLimit, $randomizer)['summary'];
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
            $tasksPerWord = TasksPerWord::from($settings['tasks_per_word']);
            $progress = $user->wordProgress()->forVisibleWords($user);
            if ($catalog === null) {
                $active = $this->legacyLearningWords($user, $methods, $wordLimit);
                $learning = $this->learningTasks($user, $active, $methods, $tasksPerWord, $this->methodsByWord($active, $methods));
                $learned = (clone $progress)->whereNotNull('learned_at');
                $reviewCount = $this->reviewLimit(count($learning), $learned->count(), $reviewSettings);
                $reviews = $learned->where('next_review_at', '<=', now())
                    ->orderBy('next_review_at')->orderBy('id')->limit($reviewCount)->with('word')->get();
            } else {
                $randomizer = $this->catalogRandomizer($user, $requestId) ?? $this->randomizer;
                $plan = $this->catalogPlan($user, $catalog, $methods, $tasksPerWord, $reviewSettings, $wordLimit, $randomizer);
                if ($plan['summary']['word_count'] === 0) {
                    throw ValidationException::withMessages(['words' => 'Для этого подхода нет подходящих слов. Выберите другой раздел или статус.']);
                }
                $active = $plan['active'];
                $learning = $this->learningTasks($user, $active, $methods, $tasksPerWord, $plan['available']);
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

    private function catalogRandomizer(User $user, ?string $requestId): ?Randomizer
    {
        // Preview and start use the same word draw when the catalogue and progress have not changed.
        return $requestId === null
            ? null
            : new Randomizer(new Xoshiro256StarStar(hash('sha256', $user->id.':'.$requestId, binary: true)));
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
        if ($wordLimit !== null) {
            $activeProgress->leastShownFirst();
        }
        [$active, $unavailable] = $activeProgress->get()
            ->partition(fn (UserWordProgress $item) => StudyMethod::availableForWord($item->word, $methods) !== []);
        if ($active->isEmpty()) {
            $message = match (true) {
                $methods === [StudyMethod::Listening] => 'В изучении нет слов с озвучкой. Добавьте слова с записью или включите другой способ обучения.',
                $methods === [StudyMethod::Spelling] && $unavailable->isNotEmpty() => 'Для составления слова нужны буквы или цифры. Проверьте карточки '.$unavailable->pluck('word.english')->implode(', ').'.',
                $unavailable->isNotEmpty() => 'Нет слов, для которых доступны выбранные способы обучения.',
                default => 'Add words to study before starting a session.',
            };
            throw ValidationException::withMessages(['words' => $message]);
        }

        return $wordLimit === null ? $active : $this->selectLearningWords($active, $wordLimit, count($methods));
    }

    private function selectLearningWords(Collection $eligible, int $slots, int $methodCount, ?Randomizer $randomizer = null): Collection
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

        $keys = ($randomizer ?? $this->randomizer)->pickArrayKeys($window, $randomSlots);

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

    private function catalogPlan(
        User $user,
        array $catalog,
        array $methods,
        TasksPerWord $tasksPerWord,
        array $settings,
        ?int $wordLimit,
        Randomizer $randomizer,
    ): array {
        $candidates = $this->catalogSelection->candidates($user, $catalog, $methods, $wordLimit);
        $candidateCount = $candidates['new']->count() + $candidates['learning']->count() + $candidates['other']->count();
        $learningCount = min($candidateCount, $wordLimit ?? $candidateCount);
        $newCount = min($learningCount, $candidates['new']->count());
        $learningSlots = min($learningCount - $newCount, $candidates['learning']->count());
        $otherCount = $learningCount - $newCount - $learningSlots;
        $methodCount = count($methods);
        $active = $candidates['new']->take($newCount)
            ->concat($this->selectLearningWords($candidates['learning'], $learningSlots, $methodCount, $randomizer))
            ->concat($this->selectLearningWords($candidates['other'], $otherCount, $methodCount, $randomizer));

        $available = $this->methodsByWord($active, $methods);
        $learningTaskCount = $tasksPerWord === TasksPerWord::One ? $learningCount : array_sum(array_map('count', $available));
        $reviews = $candidates['reviews'];
        if ($catalog['status'] === 'all') {
            $reviews = $reviews->take($this->reviewLimit($learningTaskCount, $candidates['learned_count'], $settings));
        }
        $reviewOnly = $catalog['status'] === 'learned';

        return [
            'active' => $active,
            'available' => $available,
            'reviews' => $reviews,
            'summary' => [
                'word_count' => $reviewOnly ? $reviews->count() : $learningCount,
                'section_count' => $reviewOnly ? $reviews->count() : $learningCount - $otherCount,
                'other_count' => $otherCount,
                'new_count' => $newCount,
                'learning_task_count' => $learningTaskCount,
                'review_task_count' => $reviews->count(),
            ],
        ];
    }

    /** @return array<int, list<StudyMethod>> */
    private function methodsByWord(Collection $active, array $methods): array
    {
        return $active->mapWithKeys(fn (UserWordProgress $item) => [
            $item->word_id => StudyMethod::availableForWord($item->word, $methods),
        ])->all();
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
    private function learningTasks(User $user, Collection $active, array $methods, TasksPerWord $tasksPerWord, array $available): array
    {
        if ($active->isEmpty()) {
            return [];
        }

        $usedMethods = array_merge(...array_values($available));
        $methods = array_values(array_filter($methods, fn (StudyMethod $method) => in_array($method, $usedMethods, true)));
        if ($tasksPerWord === TasksPerWord::One && count($methods) > 1) {
            return $this->singleStudyTasks->assign($user, $active, $available);
        }

        $words = $active->shuffle();
        $taskCounts = array_map('count', $available);
        $finalRound = array_keys($taskCounts, max($taskCounts), strict: true);
        if ($words->count() > 1 && $finalRound === [$words->last()->word_id]) {
            // Put the only word in the final round ahead of the others in the earlier rounds.
            $words->prepend($words->pop());
        }

        $methodCount = count($methods);
        // Reverse the offset between rounds when a forward step would repeat the last method.
        $roundStep = ($words->count() - 1) % $methodCount === 1 ? $methodCount - 1 : 1;
        $rounds = array_fill(0, $methodCount, []);
        foreach ($words as $index => $item) {
            $round = 0;
            for ($offset = 0; $offset < $methodCount; $offset++) {
                $method = $methods[($index + $offset * $roundStep) % $methodCount];
                if (in_array($method, $available[$item->word_id], true)) {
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
