<?php

namespace App\Study;

use App\Models\StudySession;
use App\Models\User;
use App\Models\UserWordProgress;
use App\Models\Word;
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
            if ($wordLimit !== null) {
                $activeProgress->orderBy('shown_count')->orderBy('last_shown_at')->orderBy('word_id')->limit($wordLimit);
            }
            $active = $activeProgress->get();
            if ($active->isEmpty()) {
                throw ValidationException::withMessages(['words' => 'Add words to study before starting a session.']);
            }

            $learning = [];
            foreach ($methods as $method) {
                $missing = $active->filter(fn (UserWordProgress $item) => ! $method->availableFor($item->word));
                if ($missing->isNotEmpty()) {
                    $words = $missing->pluck('word.english')->implode(', ');
                    $message = $method === StudyMethod::Listening
                        ? "Для аудирования нет озвучки у слов $words."
                        : "Для составления слова нужны буквы или цифры. Проверьте карточки $words.";
                    throw ValidationException::withMessages(['words' => $message]);
                }

                foreach ($active as $item) {
                    $learning[] = [$item, $method];
                }
            }
            shuffle($learning);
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
                $available = collect($methods)->filter(fn (StudyMethod $method) => $method->availableFor($item->word));
                if ($available->isEmpty()) {
                    continue;
                }
                $direction = $this->reviewDirection($item);
                $method = $available->first(fn (StudyMethod $method) => $method->direction() === $direction) ?? $available->first();
                $position = (int) ceil(($index + 1) * $learningCount / $due->count());
                $reviewsAfter[$position] = [$item, $method];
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
