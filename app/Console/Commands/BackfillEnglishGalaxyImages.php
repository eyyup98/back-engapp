<?php

namespace App\Console\Commands;

use App\EnglishGalaxy\CatalogSync;
use App\EnglishGalaxy\DictionaryExport;
use App\EnglishGalaxy\Illustrations;
use Illuminate\Console\Command;
use JsonException;
use RuntimeException;

class BackfillEnglishGalaxyImages extends Command
{
    protected $signature = 'english-galaxy:backfill-images
        {--from-export= : Каталог снимка с оригиналами pages/*.json}';

    protected $description = 'Дозагрузить иллюстрации для существующих карточек English Galaxy из сохранённых снимков';

    public function handle(DictionaryExport $export, Illustrations $illustrations): int
    {
        $lock = CatalogSync::lock();
        if (! $lock->get()) {
            $this->error('Словарь English Galaxy уже обновляется.');

            return self::FAILURE;
        }

        try {
            $directory = $this->option('from-export');
            $sources = $directory === null ? $export->savedImageSources() : $export->imageSources($directory);
            if ($sources === []) {
                throw new RuntimeException('В сохранённых снимках не найдены оригиналы страниц.');
            }
            $result = $illustrations->apply($sources, $lock);
            $this->info(sprintf(
                'Иллюстрации: скачано %d, переиспользовано %d, недоступно %d, без ссылки %d.',
                $result['downloaded_images'], $result['reused_images'], $result['unavailable_images'], $result['missing_images'],
            ));

            return self::SUCCESS;
        } catch (JsonException|RuntimeException $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
