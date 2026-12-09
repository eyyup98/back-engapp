<?php

namespace App\Study;

use App\Models\StudySession;
use App\Models\User;
use App\Models\UserWordProgress;
use App\Models\Word;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PrepareStudySession
{
    /** @return array{session: StudySession, accent: string} */
    public function create(User $user, ?string $mode, array $reviewSettings, ?int $wordLimit = null): array
    {
        return DB::transaction(function () use ($user, $mode, $reviewSettings, $wordLimit): array {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $settings = $user->resolvedStudySettings();
            $methods = array_map(StudyMethod::from(...), $mode === null ? $settings['methods'] : StudyMethod::fromLegacyMode($mode));
            if ($methods === []) {
                throw ValidationException::withMessages(['methods' => 'Включите хотя бы один способ обучения.']);
            }

            $progress = $user->wordProgress()->forVisibleWords($user);
            $activeProgress = (clone $progress)->whereNull('learned_at')->with('word');
            $listeningOnly = $methods === [StudyMethod::Listening];
            if ($wordLimit !== null) {
                $activeProgress->orderBy('shown_count')->orderBy('last_shown_at')->orderBy('word_id');
                if (! $listeningOnly) {
                    $activeProgress->limit($wordLimit);
                }
            }
            if ($listeningOnly) {
                $eligible = $activeProgress->lazy()
                    ->filter(fn (UserWordProgress $item) => StudyMethod::Listening->availableFor($item->word));
                $active = ($wordLimit === null ? $eligible : $eligible->take($wordLimit))->collect();
            } else {
                $active = $activeProgress->get();
            }

            if ($active->isEmpty()) {
                $message = $listeningOnly
                    ? 'В изучении нет слов с озвучкой. Добавьте слова с записью или включите другой способ обучения.'
                    : 'Add words to study before starting a session.';
                throw ValidationException::withMessages(['words' => $message]);
            }

            if (in_array(StudyMethod::Spelling, $methods, true)) {
                $missing = $active->filter(fn (UserWordProgress $item) => ! StudyMethod::Spelling->availableFor($item->word));
                if ($missing->isNotEmpty()) {
                    $missingWords = $missing->pluck('word.english')->implode(', ');
                    throw ValidationException::withMessages([
                        'words' => "Для составления слова нужны буквы или цифры. Проверьте карточки $missingWords.",
                    ]);
                }
            }

            $learning = $this->learningTasks($active, $methods);
            $learningCount = count($learning);

            $learned = (clone $progress)->whereNotNull('learned_at');
            $reviewCount = min(
                intdiv($learningCount, $reviewSettings['min_gap']),
                max(
                    (int) ceil($learningCount / $reviewSettings['max_gap']),
                    (int) ceil($learned->count() / $reviewSettings['horizon']),
                ),
            );
            $due = $learned->where('next_review_at', '<=', now())
                ->orderBy('next_review_at')->orderBy('id')->limit($reviewCount)->with('word')->get();
            $reviewsAfter = [];
            foreach ($due as $index => $item) {
                $position = (int) ceil(($index + 1) * $learningCount / $due->count());
                $previousMethod = $learning[$position - 1][1];
                $nextMethod = $learning[$position][1] ?? null;
                $direction = $this->reviewDirection($item);
                $method = collect($methods)
                    ->filter(fn (StudyMethod $method) => $method->availableFor($item->word))
                    ->sortBy(fn (StudyMethod $method) => [
                        (int) ($method === $previousMethod) + (int) ($method === $nextMethod),
                        $method->direction() !== $direction,
                    ])->first();
                if ($method !== null) {
                    $reviewsAfter[$position] = [$item, $method];
                }
            }

            $options = $methods === [StudyMethod::Spelling]
                ? null
                : new AnswerOptions(Word::visibleTo($user)->orderBy('frequency_rank')->orderBy('id')->get());
            $familiar = (clone $progress)->where('shown_count', '>', 0)->pluck('word_id')
                ->mapWithKeys(fn (int $id) => [$id => true])->all();
            $cards = [];
            foreach ($learning as $index => [$item, $method]) {
                $cards[] = $this->card(count($cards) + 1, $item, $method, 'learning', $options, $familiar);
                if (isset($reviewsAfter[$index + 1])) {
                    [$review, $reviewMethod] = $reviewsAfter[$index + 1];
                    $cards[] = $this->card(count($cards) + 1, $review, $reviewMethod, 'review', $options, $familiar);
                }
            }

            if ($mode === null && $user->study_settings === null) {
                $user->forceFill(['study_settings' => $settings])->save();
            }

            return [
                'session' => $user->studySessions()->create(['mode' => $mode ?? 'methods', 'cards' => $cards]),
                'accent' => $settings['accent'],
            ];
        });
    }

    /** @param Collection<int, UserWordProgress> $active */
    private function learningTasks(Collection $active, array $methods): array
    {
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
