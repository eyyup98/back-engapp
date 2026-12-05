<?php

namespace App\Console\Commands;

use App\EnglishGalaxy\DictionaryClient;
use App\EnglishGalaxy\DictionaryExport;
use App\EnglishGalaxy\WordImporter;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use JsonException;
use RuntimeException;

class SyncEnglishGalaxy extends Command
{
    protected $signature = 'english-galaxy:sync
        {--user= : ID пользователя EngApp для расчёта или импорта}
        {--from-export= : Каталог с готовыми words.csv и audio.json}
        {--audio-dir= : Каталог скачанных MP3}
        {--apply : Добавить новые карточки в указанный аккаунт EngApp}';

    protected $description = 'Выгрузить личный словарь English Galaxy и при необходимости добавить новые карточки в EngApp';

    public function handle(DictionaryClient $client, DictionaryExport $export, WordImporter $importer): int
    {
        $apply = (bool) $this->option('apply');
        try {
            $user = $this->destinationUser($apply);
            if ($apply && ! Schema::hasTable(WordImporter::TABLE)) {
                throw new RuntimeException('Перед импортом нужно применить миграцию english_galaxy_word_links.');
            }

            $source = $this->option('from-export');
            if ($source === null) {
                $words = $this->fetch($client);
                $directory = Storage::disk('local')->path($export->save($words));
            } else {
                $words = $export->read($source);
                $directory = $source;
            }

            $this->info(sprintf('Уникальных записей: %d. Избранных: %d.', count($words), array_sum(array_column($words, 'isFavorite'))));
            $this->line("CSV: {$directory}/words.csv");
            $this->line("JSON озвучки: {$directory}/audio.json");
            if (is_file("{$directory}/favorite-audio.json")) {
                $this->line("JSON озвучки избранного: {$directory}/favorite-audio.json");
            }

            if ($user !== null) {
                $audioDirectory = $this->option('audio-dir');
                $count = $apply ? $importer->apply($user, $words, $audioDirectory) : $importer->preview($user, $words, $audioDirectory);
                $label = $apply ? 'Импорт' : 'План импорта';
                $this->info(sprintf('%s для пользователя %d. Новых личных карточек и связей: %d.', $label, $user->id, $count));
            }
        } catch (JsonException) {
            $this->error('Не удалось обработать JSON выгрузки.');

            return self::FAILURE;
        } catch (RuntimeException $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function fetch(DictionaryClient $client): array
    {
        $token = trim((string) $this->secret('Токен сессии English Galaxy', false));
        if (! preg_match('#\A[A-Za-z0-9._~+/=-]+\z#', $token)) {
            throw new RuntimeException('Введите токен сессии через скрытый запрос в терминале.');
        }

        return $client->fetch($token);
    }

    private function destinationUser(bool $apply): ?User
    {
        $id = $this->option('user');
        if ($id === null && ! $apply) {
            return null;
        }
        if ((! is_string($id) && ! is_int($id)) || filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new RuntimeException('Укажите числовой ID пользователя EngApp через --user.');
        }

        return User::query()->find($id) ?? throw new RuntimeException('Пользователь EngApp с указанным ID не найден.');
    }
}
