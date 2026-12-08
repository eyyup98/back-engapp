<?php

namespace App\Console\Commands;

use App\EnglishGalaxy\CatalogSync;
use App\EnglishGalaxy\CatalogTransfer;
use App\EnglishGalaxy\DictionaryExport;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use JsonException;
use RuntimeException;

final class TransferEnglishGalaxyCatalog extends Command
{
    protected $signature = 'english-galaxy:transfer-catalog
        {--from-export= : Исходный каталог с words.csv и audio.json}
        {--levels= : JSON со списком id и level или каталог свежего снимка}
        {--apply= : Применить по сохранённому JSON плана}';

    protected $description = 'Подготовить или выполнить разовый перенос английского словаря и архивацию старых источников';

    public function handle(DictionaryExport $export, CatalogTransfer $transfer): int
    {
        $lock = CatalogSync::lock();
        if (! $lock->get()) {
            $this->error('Словарь English Galaxy уже обновляется.');

            return self::FAILURE;
        }

        try {
            $source = $this->option('from-export') ?? config('services.english_galaxy.transfer_export');
            if ($source === null) {
                throw new RuntimeException('Укажите исходную выгрузку через --from-export.');
            }

            $words = $export->read($source);
            $levelSource = $this->option('levels');
            $levels = $levelSource === null ? [] : $export->levels($levelSource);
            $plan = $transfer->plan($words, $levels);
            $path = $this->option('apply');
            if ($path === null) {
                $directory = $transfer->savePlan($plan);
                $this->line("План: {$directory}/plan.json");
            } else {
                if (! is_file($path) || ! is_readable($path) || ($contents = file_get_contents($path)) === false) {
                    throw new RuntimeException('Не удалось прочитать JSON плана.');
                }

                $directory = $transfer->apply($words, $levels, json_decode($contents, true, flags: JSON_THROW_ON_ERROR), $lock);
                $this->info('Перенос выполнен.');
            }

            $this->line("Резервная копия: {$directory}/backup.json");
            $this->info(sprintf('К переносу: %d. К архивации: %d. Без уровня: %d.',
                count($plan['transfer']), count($plan['archive']), count($plan['missing_level_ids'])));
            $this->table(['Уровень', 'Карточек'], collect($plan['level_counts'])->map(fn ($count, $level) => [$level, $count])->values()->all());
        } catch (JsonException|QueryException) {
            $this->error('Не удалось обработать план или сохранить каталог.');

            return self::FAILURE;
        } catch (RuntimeException $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
