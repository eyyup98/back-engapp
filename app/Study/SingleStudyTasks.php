<?php

namespace App\Study;

use App\Models\User;
use App\Models\UserWordProgress;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use SplPriorityQueue;

final class SingleStudyTasks
{
    /**
     * @param  Collection<int, UserWordProgress>  $words
     * @param  array<int, list<StudyMethod>>  $available
     * @return list<array{UserWordProgress, StudyMethod}>
     */
    public function assign(User $user, Collection $words, array $available): array
    {
        $history = $this->historyForWords($user, $available);
        $counts = $scores = [];
        foreach ($available as $id => $methods) {
            foreach ($methods as $method) {
                [$shown, $last] = $history[$id][$method->value] ?? [0, 0];
                $scores[$id][$method->value] = [(int) ($shown > 0), $shown, $last, random_int(0, 1_000_000)];
                $counts[$method->value] = 0;
            }
        }
        $assigned = $queues = [];
        foreach ($scores as $id => $choices) {
            $moves = $this->availableMoves($queues, $assigned);
            $best = null;
            foreach ($choices as $method => $score) {
                $this->considerPath($method, [$method => $id], $score, $counts, $moves, $best);
            }

            // Reassign along the best path. Only its last method gains an extra task.
            $counts[$best['end']]++;
            foreach ($best['path'] as $method => $translationId) {
                $assigned[$translationId] = $method;
                $this->queueMoves($queues, $translationId, $method, $scores[$translationId]);
            }
        }

        return $words->map(fn (UserWordProgress $word) => [$word, StudyMethod::from($assigned[$word->translation_id])])
            ->shuffle()->all();
    }

    private function historyForWords(User $user, array $available): array
    {
        $history = [];
        foreach (StudyHistory::presentations($user) as [$card, $presentation]) {
            $translationId = $card['translation_id'] ?? null;
            if (! isset($available[$translationId], $presentation['shown_at'])) {
                continue;
            }
            $method = StudyMethod::forCard($card);
            if ($method === null || ! in_array($method, $available[$translationId], true)) {
                continue;
            }

            $date = CarbonImmutable::parse($presentation['shown_at']);
            $shownAt = $date->getTimestamp() * 1_000_000 + $date->micro;
            [$shown, $last] = $history[$translationId][$method->value] ?? [0, $shownAt];
            $history[$translationId][$method->value] = [$shown + 1, max($last, $shownAt)];
        }

        return $history;
    }

    private function queueMoves(array &$queues, int $translationId, string $from, array $scores): void
    {
        foreach ($scores as $to => $score) {
            if ($to === $from) {
                continue;
            }
            if (! isset($queues[$from][$to])) {
                $queues[$from][$to] = new SplPriorityQueue;
                $queues[$from][$to]->setExtractFlags(SplPriorityQueue::EXTR_BOTH);
            }
            $saving = array_map(fn (int $before, int $after) => $before - $after, $scores[$from], $score);
            $queues[$from][$to]->insert($translationId, $saving);
        }
    }

    private function availableMoves(array $queues, array $assigned): array
    {
        $moves = [];
        foreach ($queues as $from => $destinations) {
            foreach ($destinations as $to => $queue) {
                while (! $queue->isEmpty()) {
                    $entry = $queue->top();
                    if ($assigned[$entry['data']] === $from) {
                        $moves[$from][$to] = [$entry['data'], $entry['priority']];
                        break;
                    }
                    $queue->extract();
                }
            }
        }

        return $moves;
    }

    private function considerPath(string $method, array $path, array $score, array $counts, array $moves, ?array &$best): void
    {
        // The slot's current count is the marginal cost of balancing. History only breaks balance ties.
        $cost = [$counts[$method], ...$score];
        if ($best === null || $cost < $best['cost']) {
            $best = ['path' => $path, 'end' => $method, 'cost' => $cost];
        }

        foreach ($moves[$method] ?? [] as $next => [$translationId, $saving]) {
            if (isset($path[$next])) {
                continue;
            }
            $nextScore = array_map(fn (int $value, int $discount) => $value - $discount, $score, $saving);
            $this->considerPath($next, $path + [$next => $translationId], $nextScore, $counts, $moves, $best);
        }
    }
}
