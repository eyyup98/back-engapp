<?php

namespace App\Study;

use App\Models\User;
use App\Models\UserWordProgress;
use App\Models\Word;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StudyStatistics
{
    private const PAGE_SIZE = 30;

    private const WORD_COUNTS = [
        'shown_count' => 0,
        'correct_count' => 0,
        'incorrect_count' => 0,
        'hinted_count' => 0,
        'unanswered_count' => 0,
        'corrected_count' => 0,
        'revealed_count' => 0,
        'first_shown_at' => null,
        'last_shown_at' => null,
        'last_review_at' => null,
        'last_review_error_at' => null,
        'learned_days' => [],
    ];

    private const BUCKET = [
        'shown' => 0,
        'word_ids' => [],
        'first_shown' => 0,
        'learned' => 0,
        'correct' => 0,
        'incorrect' => 0,
    ];

    public function forUser(User $user, array $filters): array
    {
        $timezone = $filters['timezone'] ?? config('app.timezone');
        $now = CarbonImmutable::now($timezone);
        $since = isset($filters['from']) ? CarbonImmutable::createFromFormat('!Y-m-d', $filters['from'], $timezone) : null;

        return DB::transaction(function () use ($user, $filters, $timezone, $now, $since): array {
            $progress = $this->progress($user, $filters);
            [$history, $days] = $this->aggregateHistory($user, $progress, $since, $timezone);
            $rows = [];
            foreach ($history as $wordId => $counts) {
                if ($counts['shown_count'] === 0) {
                    continue;
                }

                $firstDay = $counts['first_shown_at']->toDateString();
                if ($since === null || $counts['first_shown_at']->greaterThanOrEqualTo($since)) {
                    $days[$firstDay]['first_shown']++;
                }
                foreach ($counts['learned_days'] as $day => $total) {
                    $days[$day] ??= self::BUCKET;
                    $days[$day]['learned'] += $total;
                }
                unset($counts['learned_days']);

                $rows[] = $this->row($progress[$wordId], $counts, $now);
            }

            $ordered = $this->order($rows, $filters['sort'] ?? 'english', $filters['direction'] ?? 'asc');
            $lastPage = max(1, (int) ceil(count($ordered) / self::PAGE_SIZE));
            $page = min((int) ($filters['page'] ?? 1), $lastPage);

            return [
                'timezone' => $timezone,
                'words' => [
                    'data' => array_slice($ordered, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE),
                    'current_page' => $page,
                    'last_page' => $lastPage,
                    'per_page' => self::PAGE_SIZE,
                    'total' => count($ordered),
                ],
                'summary' => $this->summary($rows),
                'dynamics' => $this->dynamics($days, $timezone),
                'difficult' => $this->difficult($rows),
            ];
        });
    }

    private function progress(User $user, array $filters): Collection
    {
        $query = $user->wordProgress()->forVisibleWords($user)->with('word:id,english,russian,level,owner_id');
        $status = $filters['status'] ?? 'all';
        if ($status === 'learning') {
            $query->whereNull('learned_at');
        } elseif ($status === 'learned') {
            $query->whereNotNull('learned_at');
        }

        $section = $filters['section'] ?? 'all';
        if ($section !== 'all') {
            $query->whereHas('word', fn (Builder $words) => $section === 'mine'
                ? $words->where('owner_id', $user->id)
                : $words->shared()->where('level', $section));
        }

        return $query->get()->filter(fn (UserWordProgress $item) => $item->word !== null)->keyBy('word_id');
    }

    private function aggregateHistory(User $user, Collection $progress, ?CarbonImmutable $since, string $timezone): array
    {
        $words = $days = [];
        if ($progress->isEmpty()) {
            return [$words, $days];
        }

        $sessions = $user->studySessions()->whereNotNull('completed_at')->whereNotNull('history')->select('id', 'cards', 'history');
        foreach ($sessions->lazyById(25) as $session) {
            $cards = array_column($session->cards, null, 'id');
            foreach ($session->history['presentations'] ?? [] as $presentation) {
                $card = $cards[$presentation['card_id']] ?? null;
                $wordId = $card['word']['id'] ?? null;
                if ($wordId === null || ! $progress->has($wordId)) {
                    continue;
                }

                $shownAt = CarbonImmutable::parse($presentation['shown_at'])->setTimezone($timezone);
                $review = $card['kind'] === 'review';
                $counts = $words[$wordId] ?? self::WORD_COUNTS;
                $counts['first_shown_at'] = min($counts['first_shown_at'] ?? $shownAt, $shownAt);
                $counts['last_shown_at'] = max($counts['last_shown_at'] ?? $shownAt, $shownAt);
                if ($review) {
                    $counts['last_review_at'] = max($counts['last_review_at'] ?? $shownAt, $shownAt);
                }

                if (($presentation['action']['type'] ?? null) === 'learned') {
                    $learnedAt = CarbonImmutable::parse($presentation['action']['at'])->setTimezone($timezone);
                    if ($since === null || $learnedAt->greaterThanOrEqualTo($since)) {
                        $date = $learnedAt->toDateString();
                        $counts['learned_days'][$date] = ($counts['learned_days'][$date] ?? 0) + 1;
                    }
                }

                if ($since === null || $shownAt->greaterThanOrEqualTo($since)) {
                    $day = $shownAt->toDateString();
                    $days[$day] ??= self::BUCKET;
                    $days[$day]['word_ids'][$wordId] = true;
                    $this->recordPresentation($counts, $days[$day], $shownAt, $card, $presentation, $review);
                }

                $words[$wordId] = $counts;
            }
        }

        return [$words, $days];
    }

    private function recordPresentation(array &$counts, array &$day, CarbonImmutable $shownAt, array $card, array $presentation, bool $review): void
    {
        $outcome = AnswerOutcome::forPresentation($card, $presentation);
        $counts['shown_count']++;
        $counts[($outcome?->value ?? 'unanswered').'_count']++;
        $counts['revealed_count'] += isset($presentation['revealed_at']);
        $day['shown']++;
        if ($outcome === AnswerOutcome::Incorrect) {
            $counts['corrected_count'] += isset($presentation['confirmed_at']);
            $day['incorrect']++;
            if ($review) {
                $counts['last_review_error_at'] = max($counts['last_review_error_at'] ?? $shownAt, $shownAt);
            }
        } elseif ($outcome !== null) {
            $day['correct']++;
        }
    }

    private function row(UserWordProgress $progress, array $counts, CarbonImmutable $now): array
    {
        $word = $progress->word;
        $learned = $progress->learned_at;
        $answered = $counts['shown_count'] - $counts['unanswered_count'];
        $last = $counts['last_shown_at'];
        foreach (['first_shown_at', 'last_shown_at', 'last_review_at', 'last_review_error_at'] as $key) {
            $counts[$key] = $counts[$key]?->toISOString();
        }

        return [
            'id' => $word->id,
            'english' => $word->english,
            'russian' => $word->russian,
            'section' => $word->is_personal ? 'mine' : $word->level,
            'status' => $learned === null ? 'learning' : 'learned',
            'added_at' => $progress->created_at?->toISOString(),
            'learned_at' => $learned?->toISOString(),
            'due' => $learned !== null && $progress->next_review_at?->lessThanOrEqualTo($now) === true,
            ...$counts,
            'days_since_last_shown' => max(0, (int) $last->startOfDay()->diffInDays($now->startOfDay(), false)),
            'answer_count' => $answered,
            'accuracy_percent' => $answered === 0 ? null : round(100 * $counts['correct_count'] / $answered, 1),
        ];
    }

    private function summary(array $rows): array
    {
        $empty = ['words' => 0, 'learning' => 0, 'learned' => 0, 'due' => 0];
        $total = $empty;
        $sections = [];
        foreach ($rows as $row) {
            $section = $row['section'] ?? '';
            $sections[$section] ??= ['section' => $row['section'], ...$empty];
            $sections[$section]['words']++;
            $sections[$section][$row['status']]++;
            $sections[$section]['due'] += $row['due'];
            $total['words']++;
            $total[$row['status']]++;
            $total['due'] += $row['due'];
        }
        $orderedSections = array_replace(array_fill_keys([...Word::LEVELS, 'mine', ''], null), $sections);

        return [...$total, 'sections' => array_values(array_filter($orderedSections))];
    }

    private function dynamics(array $days, string $timezone): array
    {
        ksort($days);
        $byDay = $weeks = [];
        foreach ($days as $date => $counts) {
            $week = CarbonImmutable::parse($date, $timezone)->startOfWeek(CarbonInterface::MONDAY)->toDateString();
            $weeks[$week] ??= self::BUCKET;
            foreach ($counts as $key => $value) {
                $weeks[$week][$key] += $value;
            }
            $byDay[] = $this->bucket($date, $counts);
        }
        $byWeek = [];
        foreach ($weeks as $date => $counts) {
            $byWeek[] = $this->bucket($date, $counts);
        }

        return ['days' => $byDay, 'weeks' => $byWeek];
    }

    private function bucket(string $date, array $counts): array
    {
        $words = count($counts['word_ids']);
        unset($counts['word_ids']);

        return ['date' => $date, 'words' => $words, ...$counts];
    }

    private function difficult(array $rows): array
    {
        return [
            'errors' => $this->top($rows, 'incorrect_count', fn (array $row) => $row['incorrect_count'] > 0),
            'accuracy' => $this->top($rows, 'accuracy', fn (array $row) => $row['correct_count'] < $row['answer_count'], 'asc'),
            'reveals' => $this->top($rows, 'revealed_count', fn (array $row) => $row['revealed_count'] > 0),
            'review_errors' => $this->top($rows, 'last_review_error_at', fn (array $row) => $row['last_review_error_at'] !== null),
        ];
    }

    private function top(array $rows, string $field, callable $filter, string $direction = 'desc'): array
    {
        return array_slice($this->order(array_filter($rows, $filter), $field, $direction), 0, 5);
    }

    private function order(array $rows, string $field, string $direction): array
    {
        usort($rows, function (array $a, array $b) use ($field, $direction): int {
            $comparison = match ($field) {
                'english' => strcmp(Str::lower($a['english']), Str::lower($b['english'])),
                'accuracy' => $a['correct_count'] * $b['answer_count'] <=> $b['correct_count'] * $a['answer_count'],
                default => $a[$field] <=> $b[$field],
            };

            return ($direction === 'desc' ? -$comparison : $comparison) ?: $a['id'] <=> $b['id'];
        });

        return $rows;
    }
}
