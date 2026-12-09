<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Word;
use App\Study\SavePersonalWord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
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

    private const WORD_COUNTS = <<<'SQL'
        count(*) as total_count,
        count(*) - count(progress.word_id) as new_count,
        count(progress.word_id) - count(progress.learned_at) as active_count,
        count(progress.learned_at) as learned_count
        SQL;

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'level' => ['nullable', Rule::in(Word::LEVELS)],
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', Rule::in(['new', 'learning', 'learned'])],
            'source' => ['nullable', 'string', Rule::in(['mine'])],
            'sort' => ['nullable', 'string', Rule::in(['english', 'status', 'section', 'id'])],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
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
            });

        return response()->json($this->orderCatalog($words, $filters)->paginate(30)->appends($filters));
    }

    public function storePersonal(Request $request, SavePersonalWord $personalWords): JsonResponse
    {
        $fields = $request->validate(SavePersonalWord::rules());

        $result = DB::transaction(function () use ($request, $fields, $personalWords): array {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $word = $personalWords->findOrCreate($user, $fields);

            return $this->wordWithTotals($user, $word);
        });

        return response()->json($result);
    }

    public function updatePersonal(Request $request, string $wordId): JsonResponse
    {
        $result = DB::transaction(function () use ($request, $wordId): array {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $word = $user->personalWords()->findOrFail($wordId);
            $word->fill($request->validate(SavePersonalWord::rules(partial: true)));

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
            'word_ids' => ['required_without:count', 'prohibits:count,level,section,request_id', 'array', 'list', 'min:1'],
            'word_ids.*' => [
                'required', 'integer', 'distinct',
                Rule::exists('words', 'id')->where(fn (QueryBuilder $query) => $query
                    ->whereIn('id', Word::visibleTo($user)->select('words.id'))),
            ],
            'count' => ['required_without:word_ids', 'integer', 'min:1'],
            'level' => ['nullable', Rule::in(Word::LEVELS)],
            'section' => ['nullable', 'string', 'prohibits:level', Rule::in(['all', 'mine', ...Word::LEVELS])],
            'request_id' => ['nullable', 'uuid'],
        ]);

        $result = DB::transaction(function () use ($user, $selection): array {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $requestId = isset($selection['request_id']) ? strtolower($selection['request_id']) : null;
            if ($requestId !== null) {
                $requestHash = hash('sha256', json_encode([
                    (int) $selection['count'], $selection['section'] ?? null, $selection['level'] ?? null,
                ], JSON_THROW_ON_ERROR));
                $previous = DB::table('study_word_additions')->where('user_id', $user->id)->where('request_id', $requestId)->first();
                if ($previous !== null) {
                    abort_unless($previous->request_hash === $requestHash, 409, 'This request ID already has a different word selection.');

                    return ['added_word_ids' => json_decode($previous->added_word_ids, true, flags: JSON_THROW_ON_ERROR), ...$this->totals($user)];
                }
            }
            $available = Word::query()->whereNotIn('id', $user->wordProgress()->select('word_id'));

            $ids = isset($selection['word_ids'])
                ? $available->visibleTo($user)->whereKey($selection['word_ids'])->orderBy('id')->pluck('id')
                : $this->randomWordIds($available, $user, $selection);

            if ($ids->isNotEmpty()) {
                $now = now();
                $user->wordProgress()->insert($ids->map(fn (int $id) => [
                    'user_id' => $user->id,
                    'word_id' => $id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            }

            $addedIds = $ids->values()->all();
            if ($requestId !== null) {
                DB::table('study_word_additions')->insert([
                    'user_id' => $user->id,
                    'request_id' => $requestId,
                    'request_hash' => $requestHash,
                    'added_word_ids' => json_encode($addedIds, JSON_THROW_ON_ERROR),
                ]);
            }

            return ['added_word_ids' => $addedIds, ...$this->totals($user)];
        });

        return response()->json($result);
    }

    private function randomWordIds(Builder $available, User $user, array $selection): Collection
    {
        $section = $selection['section'] ?? null;
        if ($section !== null) {
            match ($section) {
                'all' => $available->visibleTo($user),
                'mine' => $available->where('owner_id', $user->id),
                default => $available->shared()->where('level', $section),
            };

            return $available->inRandomOrder()->limit(min((int) $selection['count'], $available->count()))->pluck('id');
        }

        $available->shared()->when($selection['level'] ?? null, fn (Builder $query, string $level) => $query->where('level', $level));
        $count = min((int) $selection['count'], $available->count());

        return $available->orderBy('frequency_rank')->orderBy('id')->limit($count * 3)->pluck('id')->shuffle()->take($count);
    }

    public function learn(Request $request, string $wordId): JsonResponse
    {
        return $this->changeStudyStatus($request, $wordId, learned: true);
    }

    public function relearn(Request $request, string $wordId): JsonResponse
    {
        return $this->changeStudyStatus($request, $wordId, learned: false);
    }

    private function changeStudyStatus(Request $request, string $wordId, bool $learned): JsonResponse
    {
        $result = DB::transaction(function () use ($request, $wordId, $learned): array {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $progress = $user->wordProgress()->forVisibleWords($user)->where('word_id', $wordId)->firstOrFail();
            if ($learned !== ($progress->learned_at !== null)) {
                $progress->setLearnedStatus($learned, now()->toImmutable());
                $progress->save();
            }

            return ['word_id' => $progress->word_id, 'status' => $learned ? 'learned' : 'learning', ...$this->totals($user)];
        });

        return response()->json($result);
    }

    private function catalog(User $user): Builder
    {
        return $this->visibleWordsWithProgress($user)
            ->select('words.*')
            ->selectRaw('progress.word_id is not null as is_added')
            ->selectRaw(self::WORD_STATUS.' as status')
            ->withCasts(['is_added' => 'boolean']);
    }

    private function visibleWordsWithProgress(User $user): Builder
    {
        $progress = $user->wordProgress()->select('word_id', 'learned_at');

        return Word::visibleTo($user)
            ->leftJoinSub($progress, 'progress', 'progress.word_id', '=', 'words.id');
    }

    private function orderCatalog(Builder $query, array $filters): Builder
    {
        $sort = $filters['sort'] ?? null;
        if ($sort === null) {
            if (isset($filters['search'])) {
                $search = $filters['search'];
                $query->orderByRaw('case when lower(words.english) = lower(?) or lower(words.russian) = lower(?) then 0 else 1 end', [$search, $search]);
            }

            return $query->orderByRaw('words.frequency_rank is null')->orderBy('words.frequency_rank')->orderBy('words.id');
        }

        $direction = $filters['direction'] ?? 'asc';
        if ($sort === 'id') {
            return $query->orderBy('words.id', $direction);
        }

        match ($sort) {
            'english' => $query->orderBy(DB::raw('lower(words.english)'), $direction),
            'status' => $query->orderBy(DB::raw('progress.word_id is not null'), $direction)
                ->orderBy(DB::raw('progress.learned_at is not null'), $direction),
            'section' => $query->orderBy(DB::raw('case when words.owner_id is not null then 2 when words.level is null then 1 else 0 end'), $direction)
                ->orderBy(DB::raw('case when words.owner_id is null then words.level end'), $direction),
        };

        return $query->orderBy('words.id');
    }

    private function wordWithTotals(User $user, Word $word): array
    {
        return ['word' => $this->catalog($user)->findOrFail($word->id), ...$this->totals($user)];
    }

    private function progressCounts(User $user): array
    {
        $counts = $this->visibleWordsWithProgress($user)
            ->select('words.level', 'words.owner_id')
            ->selectRaw(self::WORD_COUNTS)
            ->groupBy('words.level', 'words.owner_id')
            ->get();
        $sharedCounts = $counts->whereNull('owner_id')->keyBy('level');
        $personalCounts = $counts->where('owner_id', $user->id);

        $levelCounts = array_map(static function (string $level) use ($sharedCounts): array {
            $row = $sharedCounts->get($level);

            return [
                'level' => $level,
                'total_count' => (int) ($row?->total_count ?? 0),
                'new_count' => (int) ($row?->new_count ?? 0),
                'active_count' => (int) ($row?->active_count ?? 0),
                'learned_count' => (int) ($row?->learned_count ?? 0),
            ];
        }, Word::LEVELS);

        return [
            'new_count' => (int) $counts->sum('new_count'),
            'active_count' => (int) $counts->sum('active_count'),
            'learned_count' => (int) $counts->sum('learned_count'),
            'level_counts' => $levelCounts,
            'personal_counts' => [
                'total_count' => (int) $personalCounts->sum('total_count'),
                'new_count' => (int) $personalCounts->sum('new_count'),
                'active_count' => (int) $personalCounts->sum('active_count'),
                'learned_count' => (int) $personalCounts->sum('learned_count'),
            ],
        ];
    }

    private function totals(User $user): array
    {
        $counts = $this->visibleWordsWithProgress($user)->selectRaw(self::WORD_COUNTS)->firstOrFail();

        return [
            'new_count' => (int) $counts->new_count,
            'active_count' => (int) $counts->active_count,
            'learned_count' => (int) $counts->learned_count,
        ];
    }
}
