<?php

namespace App\Console\Commands;

use App\EnglishGalaxy\CatalogSync;
use App\EnglishGalaxy\DictionaryExport;
use App\EnglishGalaxy\WordImporter;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use JsonException;
use RuntimeException;

class SyncEnglishGalaxy extends Command
{
    protected $signature = 'english-galaxy:sync
        {--from-export= : Каталог с готовыми words.csv и audio.json}
        {--audio-dir= : Каталог с локальными MP3}
        {--prompt-token : Запросить токен скрытым вводом}
        {--apply : Добавить новые карточки в общий словарь}';

    protected $description = 'Сохранить полный снимок English Galaxy и при необходимости пополнить общий словарь';

    public function handle(CatalogSync $sync, DictionaryExport $export, WordImporter $importer): int
    {
        try {
            $directory = $this->option('from-export');
            $token = $directory === null ? $this->token() : null;
            $lock = CatalogSync::lock();
            if (! $lock->get()) {
                throw new RuntimeException('Словарь English Galaxy уже обновляется.');
            }

            try {
                if ($directory === null) {
                    ['words' => $words, 'directory' => $directory] = $sync->snapshot($token, $lock);
                } else {
                    $words = $export->read($directory);
                }

                $this->info(sprintf('Уникальных записей: %d.', count($words)));
                $this->line("Выгрузка: {$directory}");
                if ($this->option('apply')) {
                    $result = $sync->apply($words, $lock, $this->option('audio-dir'));
                    $this->info(sprintf('Добавлено слов: %d. Скачано дорожек: %d.', $result['added'], $result['downloaded_tracks']));
                    $this->info(sprintf(
                        'Иллюстрации: скачано %d, переиспользовано %d, недоступно %d, без ссылки %d.',
                        $result['downloaded_images'], $result['reused_images'], $result['unavailable_images'], $result['missing_images'],
                    ));
                } else {
                    $this->info(sprintf('Новых ID: %d.', $importer->countNew($words)));
                }
            } finally {
                $lock->release();
            }
        } catch (JsonException|QueryException) {
            $this->error('Не удалось обработать выгрузку или сохранить каталог.');

            return self::FAILURE;
        } catch (RuntimeException $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function token(): string
    {
        $userId = config('services.english_galaxy.sync_user_id');
        if (! $this->option('prompt-token')) {
            $token = CatalogSync::tokenFor($userId === null ? null : User::find($userId));
            if ($token !== null) {
                return $token;
            }
        }

        $token = trim((string) $this->secret('Токен сессии English Galaxy', false));
        if (! CatalogSync::validToken($token)) {
            throw new RuntimeException('Введите токен сессии через скрытый запрос в терминале.');
        }

        return $token;
    }
}
