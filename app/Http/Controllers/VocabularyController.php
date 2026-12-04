<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Word;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class VocabularyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'level' => ['nullable', Rule::in(Word::LEVELS)],
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', Rule::in(['new', 'learning', 'learned'])],
        ]);

        $progress = $request->user()->wordProgress()->select('word_id', 'learned_at');
        $statusExpression = <<<'SQL'
            case
                when progress.word_id is null then 'new'
                when progress.learned_at is null then 'learning'
                else 'learned'
            end
            SQL;

        $words = Word::query()
            ->leftJoinSub($progress, 'progress', 'progress.word_id', '=', 'words.id')
            ->select('words.*')
            ->selectRaw('progress.word_id is not null as is_added')
            ->selectRaw("$statusExpression as status")
            ->withCasts(['is_added' => 'boolean'])
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query
                ->whereRaw("$statusExpression = ?", [$status]))
            ->when($filters['level'] ?? null, fn (Builder $query, string $level) => $query->where('level', $level))
            ->when(isset($filters['search']), function (Builder $query) use ($filters): void {
                $pattern = '%'.$filters['search'].'%';
                $query->where(fn (Builder $matches) => $matches
                    ->whereLike('english', $pattern)
                    ->orWhereLike('russian', $pattern));
            })
            ->orderBy('frequency_rank')
            ->orderBy('id')
            ->paginate(30)
            ->appends($filters);

        return response()->json($words);
    }

    public function progress(Request $request): JsonResponse
    {
        $user = $request->user();
        $words = $user->wordProgress()
            ->with('word')
            ->orderBy('id')
            ->paginate(30);

        return response()->json([...$words->toArray(), ...$this->progressCounts($user)]);
    }

    public function store(Request $request): JsonResponse
    {
        $selection = $request->validate([
            'word_ids' => ['required_without:count', 'prohibits:count,level', 'array', 'list', 'min:1'],
            'word_ids.*' => ['required', 'integer', 'distinct', 'exists:words,id'],
            'count' => ['required_without:word_ids', 'integer', 'min:1'],
            'level' => ['nullable', Rule::in(Word::LEVELS)],
        ]);

        $result = DB::transaction(function () use ($request, $selection): array {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $available = Word::query()->whereNotIn('id', $user->wordProgress()->select('word_id'));

            if (isset($selection['word_ids'])) {
                $ids = $available->whereKey($selection['word_ids'])->orderBy('id')->pluck('id');
            } else {
                $available->when($selection['level'] ?? null, fn (Builder $query, string $level) => $query->where('level', $level));
                $count = min((int) $selection['count'], $available->count());
                $ids = $available->orderBy('frequency_rank')->orderBy('id')
                    ->limit($count * 3)
                    ->pluck('id')
                    ->shuffle()
                    ->take($count);
            }

            if ($ids->isNotEmpty()) {
                $now = now();
                $user->wordProgress()->insert($ids->map(fn (int $id) => [
                    'user_id' => $user->id,
                    'word_id' => $id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            }

            return ['added_word_ids' => $ids->values()->all(), ...$this->totals($user)];
        });

        return response()->json($result);
    }

    public function relearn(Request $request, string $wordId): JsonResponse
    {
        $result = DB::transaction(function () use ($request, $wordId): array {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $progress = $user->wordProgress()->where('word_id', $wordId)->firstOrFail();
            if ($progress->learned_at !== null) {
                $progress->setLearnedStatus(false, now()->toImmutable());
                $progress->save();
            }

            return ['word_id' => $progress->word_id, 'status' => 'learning', ...$this->totals($user)];
        });

        return response()->json($result);
    }

    private function progressCounts(User $user): array
    {
        $progress = $user->wordProgress()->select('word_id', 'learned_at');
        $counts = Word::query()
            ->leftJoinSub($progress, 'progress', 'progress.word_id', '=', 'words.id')
            ->select('words.level')
            ->selectRaw('count(*) as total_count, count(progress.word_id) as added_count, count(progress.learned_at) as learned_count')
            ->groupBy('words.level')
            ->get()
            ->keyBy('level');

        $learned = (int) $counts->sum('learned_count');
        $levelCounts = array_map(static function (string $level) use ($counts): array {
            $row = $counts->get($level);

            return [
                'level' => $level,
                'total_count' => (int) ($row?->total_count ?? 0),
                'learned_count' => (int) ($row?->learned_count ?? 0),
            ];
        }, Word::LEVELS);

        return [
            'active_count' => (int) $counts->sum('added_count') - $learned,
            'learned_count' => $learned,
            'level_counts' => $levelCounts,
        ];
    }

    private function totals(User $user): array
    {
        $counts = $user->wordProgress()->selectRaw('count(*) as total, count(learned_at) as learned')->firstOrFail();

        return [
            'active_count' => (int) $counts->total - (int) $counts->learned,
            'learned_count' => (int) $counts->learned,
        ];
    }
}
