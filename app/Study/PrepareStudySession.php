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
    public function create(User $user, string $mode, array $reviewSettings, ?int $wordLimit = null): StudySession
    {
        return DB::transaction(function () use ($user, $mode, $reviewSettings, $wordLimit): StudySession {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $progress = $user->wordProgress()->forVisibleWords($user);
            $activeProgress = (clone $progress)->whereNull('learned_at')->with('word');
            if ($wordLimit !== null) {
                $activeProgress->orderBy('shown_count')->orderBy('last_shown_at')->orderBy('word_id')->limit($wordLimit);
            }
            $active = $activeProgress->get()->shuffle();
            if ($active->isEmpty()) {
                throw ValidationException::withMessages(['words' => 'Add words to study before starting a session.']);
            }

            $fixedDirection = match ($mode) {
                'ru' => Direction::RussianToEnglish,
                'en' => Direction::EnglishToRussian,
                'mixed' => null,
            };

            $learning = [];
            $reverse = [];
            foreach ($active as $item) {
                $direction = $fixedDirection ?? Direction::cases()[random_int(0, 1)];
                $learning[] = [$item, $direction];
                if ($mode === 'mixed') {
                    $reverse[] = [$item, $direction->opposite()];
                }
            }
            $learning = [...$learning, ...$reverse];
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
                $reviewsAfter[$position] = [$item, $fixedDirection ?? $this->reviewDirection($item)];
            }

            $options = new AnswerOptions(Word::visibleTo($user)->orderBy('frequency_rank')->orderBy('id')->get());
            $familiar = (clone $progress)->where('shown_count', '>', 0)->pluck('word_id')
                ->mapWithKeys(fn (int $id) => [$id => true])->all();
            $cards = [];
            foreach ($learning as $index => [$item, $direction]) {
                $cards[] = $this->card(count($cards) + 1, $item, $direction, 'learning', $options, $familiar);
                if (isset($reviewsAfter[$index + 1])) {
                    [$review, $reviewDirection] = $reviewsAfter[$index + 1];
                    $cards[] = $this->card(count($cards) + 1, $review, $reviewDirection, 'review', $options, $familiar);
                }
            }

            return $user->studySessions()->create(['mode' => $mode, 'cards' => $cards]);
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
        Direction $direction,
        string $kind,
        AnswerOptions $options,
        array $familiar,
    ): array {
        return [
            'id' => $id,
            'kind' => $kind,
            'direction' => $direction->value,
            'word' => $item->word->only(['id', 'english', 'russian', 'ipa', 'level', 'audio']),
            'prompt' => $direction->prompt($item->word),
            'options' => $options->for($item->word, $direction, $item->shown_count === 0 ? $familiar : []),
            'answer_id' => $item->word_id,
        ];
    }
}
