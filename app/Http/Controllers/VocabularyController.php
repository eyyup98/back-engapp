<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Word;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VocabularyController extends Controller
{
    private const WORD_STATUS = <<<'SQL'
        case
            when progress.word_id is null then 'new'
            when progress.learned_at is null then 'learning'
            else 'learned'
        end
        SQL;

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'level' => ['nullable', Rule::in(Word::LEVELS)],
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', Rule::in(['new', 'learning', 'learned'])],
            'source' => ['nullable', 'string', Rule::in(['mine'])],
        ]);
        $user = $request->user();

        $words = $this->catalog($user)
            ->when(($filters['source'] ?? null) === 'mine', fn (Builder $query) => $query->where('words.owner_id', $user->id))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query
                ->whereRaw(self::WORD_STATUS.' = ?', [$status]))
            ->when($filters['level'] ?? null, fn (Builder $query, string $level) => $query->where('level', $level))
            ->when(isset($filters['search']), function (Builder $query) use ($filters): void {
                $pattern = '%'.$filters['search'].'%';
                $query->where(fn (Builder $matches) => $matches
                    ->whereLike('english', $pattern)
                    ->orWhereLike('russian', $pattern));
            })
            ->orderByRaw('words.frequency_rank is null')
            ->orderBy('frequency_rank')
            ->orderBy('id')
            ->paginate(30)
            ->appends($filters);

        return response()->json($words);
    }

    public function storePersonal(Request $request): JsonResponse
    {
        $fields = $request->validate($this->personalWordRules());
        $pair = Arr::only($fields, ['english', 'russian']);

        $result = DB::transaction(function () use ($request, $fields, $pair): array {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $word = $user->personalWords()->withTrashed()->where($pair)->first()
                ?? Word::shared()->where($pair)->first()
                ?? $user->personalWords()->create($fields);

            if ($word->trashed()) {
                $word->restore();
            }
            $user->wordProgress()->firstOrCreate(['word_id' => $word->id]);

            return $this->wordWithTotals($user, $word);
        });

        return response()->json($result);
    }

    public function updatePersonal(Request $request, string $wordId): JsonResponse
    {
        $result = DB::transaction(function () use ($request, $wordId): array {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $word = $user->personalWords()->findOrFail($wordId);
            $word->fill($request->validate($this->personalWordRules(partial: true)));

            if ($word->isDirty(['english', 'russian']) && Word::withTrashed()->visibleTo($user)
                ->where($word->only(['english', 'russian']))->whereKeyNot($word->id)->exists()) {
                throw ValidationException::withMessages([
                    'english' => 'This pair already exists in your personal dictionary or the shared dictionary.',
                ]);
            }

            $word->save();

            return $this->wordWithTotals($user, $word);
        });

        return response()->json($result);
    }

    public function deletePersonal(Request $request, string $wordId): JsonResponse
    {
        $result = DB::transaction(function () use ($request, $wordId): array {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $word = $user->personalWords()->withTrashed()->findOrFail($wordId);
            if (! $word->trashed()) {
                $word->delete();
            }

            return ['word_id' => $word->id, ...$this->totals($user)];
        });

        return response()->json($result);
    }

    public function progress(Request $request): JsonResponse
    {
        $user = $request->user();
        $words = $user->wordProgress()
            ->forVisibleWords($user)
            ->with('word')
            ->orderBy('id')
            ->paginate(30);

        return response()->json([...$words->toArray(), ...$this->progressCounts($user)]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $selection = $request->validate([
            'word_ids' => ['required_without:count', 'prohibits:count,level', 'array', 'list', 'min:1'],
            'word_ids.*' => [
                'required', 'integer', 'distinct',
                Rule::exists('words', 'id')->where(fn (QueryBuilder $query) => $query
                    ->whereIn('id', Word::visibleTo($user)->select('words.id'))),
            ],
            'count' => ['required_without:word_ids', 'integer', 'min:1'],
            'level' => ['nullable', Rule::in(Word::LEVELS)],
        ]);

        $result = DB::transaction(function () use ($user, $selection): array {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $available = Word::query()->whereNotIn('id', $user->wordProgress()->select('word_id'));

            if (isset($selection['word_ids'])) {
                $ids = $available->visibleTo($user)->whereKey($selection['word_ids'])->orderBy('id')->pluck('id');
            } else {
                $available->shared()
                    ->when($selection['level'] ?? null, fn (Builder $query, string $level) => $query->where('level', $level));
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
            $progress = $user->wordProgress()->forVisibleWords($user)->where('word_id', $wordId)->firstOrFail();
            if ($progress->learned_at !== null) {
                $progress->setLearnedStatus(false, now()->toImmutable());
                $progress->save();
            }

            return ['word_id' => $progress->word_id, 'status' => 'learning', ...$this->totals($user)];
        });

        return response()->json($result);
    }

    private function personalWordRules(bool $partial = false): array
    {
        $text = ($partial ? 'sometimes|' : '').'required|string|max:255';

        return ['english' => $text, 'russian' => $text, 'ipa' => ['nullable', 'string', 'max:255']];
    }

    private function catalog(User $user): Builder
    {
        $progress = $user->wordProgress()->select('word_id', 'learned_at');

        return Word::visibleTo($user)
            ->leftJoinSub($progress, 'progress', 'progress.word_id', '=', 'words.id')
            ->select('words.*')
            ->selectRaw('progress.word_id is not null as is_added')
            ->selectRaw(self::WORD_STATUS.' as status')
            ->withCasts(['is_added' => 'boolean']);
    }

    private function wordWithTotals(User $user, Word $word): array
    {
        return ['word' => $this->catalog($user)->findOrFail($word->id), ...$this->totals($user)];
    }

    private function progressCounts(User $user): array
    {
        $progress = $user->wordProgress()->select('word_id', 'learned_at');
        $counts = Word::shared()
            ->leftJoinSub($progress, 'progress', 'progress.word_id', '=', 'words.id')
            ->select('words.level')
            ->selectRaw('count(*) as total_count, count(progress.learned_at) as learned_count')
            ->groupBy('words.level')
            ->get()
            ->keyBy('level');

        $levelCounts = array_map(static function (string $level) use ($counts): array {
            $row = $counts->get($level);

            return [
                'level' => $level,
                'total_count' => (int) ($row?->total_count ?? 0),
                'learned_count' => (int) ($row?->learned_count ?? 0),
            ];
        }, Word::LEVELS);

        return [...$this->totals($user), 'level_counts' => $levelCounts];
    }

    private function totals(User $user): array
    {
        $counts = $user->wordProgress()->forVisibleWords($user)
            ->selectRaw('count(*) as total, count(learned_at) as learned')->firstOrFail();

        return [
            'active_count' => (int) $counts->total - (int) $counts->learned,
            'learned_count' => (int) $counts->learned,
        ];
    }
}
