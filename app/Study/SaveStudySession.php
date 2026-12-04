<?php

namespace App\Study;

use App\Models\User;
use App\Models\UserWordProgress;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SaveStudySession
{
    public function complete(User $user, string $sessionId, string $reason, array $presentations): array
    {
        $history = [
            'reason' => $reason,
            'presentations' => array_map($this->normalizePresentation(...), $presentations),
        ];
        $hash = hash('sha256', json_encode($history, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($user, $sessionId, $history, $hash): array {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $session = $user->studySessions()->lockForUpdate()->findOrFail($sessionId);
            if ($session->completed_at !== null) {
                abort_unless(hash_equals($session->result_hash, $hash), 409, 'This session already has another result.');

                return $session->summary;
            }

            $cards = collect($session->cards)->keyBy('id');
            $progress = $user->wordProgress()->whereIn('word_id', $cards->pluck('word.id')->unique())
                ->get()->keyBy('word_id');
            $summary = [
                'session_id' => $session->id,
                'reason' => $history['reason'],
                'shown' => 0,
                'correct' => 0,
                'incorrect' => 0,
                'hinted' => 0,
                'learned' => 0,
                'relearning' => 0,
            ];
            $previousCard = 0;
            $removedFromLearning = [];
            foreach ($history['presentations'] as $index => $presentation) {
                $card = $cards->get($presentation['card_id']);
                $field = "presentations.{$index}";
                if ($card === null || $presentation['card_id'] <= $previousCard) {
                    $this->invalid($field.'.card_id', 'Cards must be presented once and in the order of the session.');
                }

                $item = $progress->get($card['word']['id']);
                if ($item === null) {
                    $this->invalid($field.'.card_id', 'This word is unavailable.');
                }
                if ($card['kind'] === 'learning' && isset($removedFromLearning[$item->word_id])) {
                    $this->invalid($field.'.card_id', 'Skip remaining learning cards after marking a word as learned.');
                }

                $this->apply($item, $card, $presentation, $field, $summary);
                if (($presentation['action']['type'] ?? null) === 'learned') {
                    $removedFromLearning[$item->word_id] = true;
                }
                $previousCard = $presentation['card_id'];
            }

            $session->forceFill([
                'history' => $history,
                'summary' => $summary,
                'result_hash' => $hash,
                'completed_at' => now(),
            ])->save();

            return $summary;
        });
    }

    private function apply(UserWordProgress $item, array $card, array $presentation, string $field, array &$summary): void
    {
        $shownAt = CarbonImmutable::parse($presentation['shown_at']);
        $answer = $presentation['answer'];
        $revealedAt = $presentation['revealed_at'];
        $confirmedAt = $presentation['confirmed_at'];
        $action = $presentation['action'];

        foreach ([
            'answer.at' => $answer['at'] ?? null,
            'revealed_at' => $revealedAt,
            'action.at' => $action['at'] ?? null,
        ] as $key => $time) {
            if ($time !== null && CarbonImmutable::parse($time)->lessThan($shownAt)) {
                $this->invalid($field.'.'.$key, 'The action cannot precede the card presentation.');
            }
        }

        $outcome = null;
        if ($answer !== null) {
            if (! in_array($answer['option_id'], array_column($card['options'], 'id'), true)) {
                $this->invalid($field.'.answer.option_id', 'The answer does not belong to this card.');
            }

            $outcome = match (true) {
                $answer['option_id'] !== $card['answer_id'] => 'incorrect',
                $revealedAt !== null && CarbonImmutable::parse($revealedAt)->lessThanOrEqualTo($answer['at']) => 'hinted',
                default => 'correct',
            };
        }

        if ($confirmedAt !== null && ($outcome !== 'incorrect'
            || CarbonImmutable::parse($confirmedAt)->lessThan($answer['at']))) {
            $this->invalid($field.'.confirmed_at', 'Confirmations must follow an incorrect answer.');
        }

        if ($action !== null && $action['type'] !== ($card['kind'] === 'review' ? 'relearn' : 'learned')) {
            $this->invalid($field.'.action.type', 'This action is unavailable for the card.');
        }

        $item->shown_count++;
        if ($item->last_shown_at === null || $shownAt->greaterThan($item->last_shown_at)) {
            $item->last_shown_at = $shownAt;
        }
        $summary['shown']++;

        if ($outcome !== null) {
            $answers = $item->answers ?? [];
            $direction = $card['direction'];
            $answers[$direction][$outcome] = ($answers[$direction][$outcome] ?? 0) + 1;
            $item->answers = $answers;
            $summary[$outcome]++;
        }

        if ($card['kind'] === 'review' && $item->next_review_at !== null && $shownAt->greaterThanOrEqualTo($item->next_review_at)) {
            $reviewedAt = $confirmedAt ?? ($outcome === 'incorrect' ? null : ($answer['at'] ?? null));
            if ($reviewedAt !== null) {
                $intervals = config('study.review_intervals');
                $item->review_step = min($item->review_step + 1, count($intervals) - 1);
                $item->next_review_at = CarbonImmutable::parse($reviewedAt)->addDays($intervals[$item->review_step]);
            }
        }

        if ($action !== null) {
            $this->applyStatus($item, $action, $summary);
        }

        $item->save();
    }

    private function applyStatus(UserWordProgress $item, array $action, array &$summary): void
    {
        $time = CarbonImmutable::parse($action['at']);
        if ($item->status_changed_at !== null && $time->lessThan($item->status_changed_at)) {
            return;
        }

        $item->status_changed_at = $time;
        $learned = $action['type'] === 'learned';
        if ($learned === ($item->learned_at !== null)) {
            return;
        }

        $item->learned_at = $learned ? $time : null;
        $item->next_review_at = $learned ? $time->addDays(config('study.review_intervals.0')) : null;
        $item->review_step = 0;
        $summary[$learned ? 'learned' : 'relearning']++;
    }

    private function normalizePresentation(array $value): array
    {
        $answer = $value['answer'] ?? null;
        $action = $value['action'] ?? null;

        return [
            'card_id' => (int) $value['card_id'],
            'shown_at' => $this->normalizeTime($value['shown_at']),
            'revealed_at' => $this->normalizeTime($value['revealed_at'] ?? null),
            'answer' => $answer === null ? null : [
                'option_id' => (int) $answer['option_id'],
                'at' => $this->normalizeTime($answer['at']),
            ],
            'confirmed_at' => $this->normalizeTime($value['confirmed_at'] ?? null),
            'action' => $action === null ? null : [
                'type' => $action['type'],
                'at' => $this->normalizeTime($action['at']),
            ],
        ];
    }

    private function normalizeTime(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value)->toISOString();
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
