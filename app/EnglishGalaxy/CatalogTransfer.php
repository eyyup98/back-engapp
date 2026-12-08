<?php

namespace App\EnglishGalaxy;

use App\Models\Word;
use Illuminate\Cache\DatabaseLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class CatalogTransfer
{
    public function plan(array $words, array $levels): array
    {
        $export = collect($words)->keyBy('id');
        $catalogId = Schema::hasColumn('words', 'english_galaxy_id') ? 'words.english_galaxy_id' : null;
        $links = DB::table(WordImporter::LEGACY_LINKS.' as links')->join('words', 'words.id', '=', 'links.word_id')
            ->orderBy('links.english_galaxy_id')
            ->select(['links.english_galaxy_id', 'links.word_id', 'links.user_id', 'words.owner_id', 'words.deleted_at'])
            ->selectRaw(($catalogId ?? 'null').' as catalog_id')->get();

        $transfer = $missing = $byExternalId = $byWordId = [];
        $counts = array_fill_keys(Word::LEVELS, 0);
        foreach ($links as $link) {
            $id = (int) $link->english_galaxy_id;
            $wordId = (int) $link->word_id;
            if (($byExternalId[$id] ?? $wordId) !== $wordId || ($byWordId[$wordId] ?? $id) !== $id) {
                throw new RuntimeException("Есть неоднозначная связь English Galaxy ID {$id} с карточкой EngApp № {$wordId}.");
            }
            $byExternalId[$id] = $wordId;
            $byWordId[$wordId] = $id;
            $entry = $export->get($id);
            if ($entry === null) {
                throw new RuntimeException("В исходной выгрузке отсутствует связанная карточка English Galaxy ID {$id}.");
            }
            if ($link->owner_id === null && (int) $link->catalog_id === $id && $link->deleted_at === null) {
                continue;
            }
            if ($link->owner_id === null || (int) $link->owner_id !== (int) $link->user_id || $link->deleted_at !== null) {
                throw new RuntimeException("Карточка EngApp № {$wordId} сменила владельца или была удалена. Проверьте её перед переносом.");
            }

            $originalLevel = DictionaryExport::level($entry['level'] ?? null);
            if ($originalLevel !== null && isset($levels[$id]) && $levels[$id] !== $originalLevel) {
                throw new RuntimeException("В источниках расходится уровень English Galaxy ID {$id}.");
            }
            $sourceLevel = $levels[$id] ?? $originalLevel;
            $level = $sourceLevel === null ? null : Word::LEVELS[$sourceLevel - 1];
            if ($level === null) {
                $missing[] = $id;
            } else {
                $counts[$level]++;
            }
            $transfer[] = ['english_galaxy_id' => $id, 'word_id' => $wordId, 'user_id' => (int) $link->user_id, 'level' => $level];
        }

        $unlinked = array_values(array_diff($export->keys()->all(), array_keys($byExternalId)));
        if ($unlinked !== []) {
            throw new RuntimeException('Для ID из исходной выгрузки нет прежних связей: '.implode(', ', $unlinked));
        }

        $archive = $transfer === [] ? [] : Word::shared()->when($catalogId !== null, fn ($words) => $words->whereNull($catalogId))
            ->orderBy('id')->pluck('id')->all();

        return ['transfer' => $transfer, 'archive' => $archive, 'missing_level_ids' => $missing, 'level_counts' => $counts];
    }

    public function savePlan(array $plan): string
    {
        $directory = 'english-galaxy/transfers/'.now()->format('Ymd-His').'-'.Str::ulid();
        $affected = array_merge($plan['archive'], array_column($plan['transfer'], 'word_id'));
        $backup = [
            'words' => DB::table('words')->whereIntegerInRaw('id', $affected)->orderBy('id')->get(),
            'user_word_progress' => DB::table('user_word_progress')->whereIntegerInRaw('word_id', $affected)->orderBy('id')->get(),
            'english_galaxy_word_links' => DB::table(WordImporter::LEGACY_LINKS)->whereIntegerInRaw('word_id', $affected)->get(),
            'study_sessions' => DB::table('study_sessions')->orderBy('id')->get(),
        ];

        $disk = Storage::disk('local');
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT;
        if (! $disk->put("{$directory}/backup.json", json_encode($backup, $flags)."\n", 'private')
            || ! $disk->put("{$directory}/plan.json", json_encode($plan, $flags)."\n", 'private')) {
            throw new RuntimeException('Не удалось сохранить план и резервную копию.');
        }

        return $disk->path($directory);
    }

    public function apply(array $words, array $levels, array $reviewed, DatabaseLock $lock): string
    {
        return DB::transaction(function () use ($words, $levels, $reviewed, $lock): string {
            $plan = $this->plan($words, $levels);
            if ($plan !== $reviewed || $plan['missing_level_ids'] !== [] || ! $lock->isOwnedByCurrentProcess()) {
                throw new RuntimeException('Для переноса нужен актуальный сухой прогон со всеми уровнями.');
            }

            $backup = $this->savePlan($plan);
            $archived = DB::table('words')->whereIntegerInRaw('id', $plan['archive'])
                ->whereNull('owner_id')->whereNull('deleted_at')->whereNull('english_galaxy_id')->update(['deleted_at' => now()]);
            if ($archived !== count($plan['archive'])) {
                throw new RuntimeException('Состав прежнего каталога изменился. Подготовьте новый план.');
            }

            foreach ($plan['transfer'] as $entry) {
                $moved = DB::table('words')->where('id', $entry['word_id'])->where('owner_id', $entry['user_id'])
                    ->whereNull('deleted_at')->whereNull('english_galaxy_id')->update([
                        'owner_id' => null, 'english_galaxy_id' => $entry['english_galaxy_id'], 'level' => $entry['level'],
                    ]);
                if ($moved !== 1) {
                    throw new RuntimeException('Состав личных карточек изменился. Подготовьте новый план.');
                }
            }

            return $backup;
        });
    }
}
