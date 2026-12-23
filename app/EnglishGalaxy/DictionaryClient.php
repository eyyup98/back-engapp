<?php

namespace App\EnglishGalaxy;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use SensitiveParameter;

class DictionaryClient
{
    public const URL = 'https://api-prod-englishgalaxy.proxy-galaxy.com/api/dict/list';

    public const USER_AGENT = 'English Galaxy/1.7.4 (ru.englishgalaxy.ios; build:270; iOS 27.2.0) Alamofire/5.9.1';

    private const PAGE_SIZE = 100;

    public function fetch(#[SensitiveParameter] string $token): array
    {
        $client = Http::asJson()->withHeaders([
            'Accept' => '*/*',
            'Accept-Language' => 'ru-DE;q=1.0, de-DE;q=0.9, en-DE;q=0.8',
            'Accept-Encoding' => 'br;q=1.0, gzip;q=0.9, deflate;q=0.8',
            'Connection' => 'keep-alive',
        ])->withUserAgent(self::USER_AGENT)->withToken($token)
            ->withOptions(['version' => '1.1'])->withoutRedirecting()->connectTimeout(10)->timeout(30);

        $words = $pages = [];
        $total = $lastPage = null;
        for ($page = 1; $page <= ($lastPage ?? 1); $page++) {
            try {
                $response = $client->post(self::URL, [
                    'count' => self::PAGE_SIZE, 'native' => 'ru', 'target' => 'en', 'page' => $page, 'sort' => 'alpha',
                ]);
            } catch (ConnectionException) {
                throw new RuntimeException("English Galaxy, страница {$page}: ошибка соединения.");
            }

            if (! $response->ok()) {
                throw new DictionaryRequestFailed($page, $response->status());
            }

            $data = $this->validatePage($response->json(), $page);
            if (str_contains($response->body(), $token)) {
                throw new RuntimeException("English Galaxy, страница {$page}: ответ содержит данные авторизации.");
            }
            $pages[$page] = $response->body();
            $pagination = $data['pagination'];
            $total ??= (int) $pagination['total'];
            $lastPage ??= (int) $pagination['lastPage'];
            if ((int) $pagination['currentPage'] !== $page || (int) $pagination['total'] !== $total
                || (int) $pagination['lastPage'] !== $lastPage || $lastPage > max(1, $total)
                || ($data['words'] === [] && $total !== 0)) {
                throw new RuntimeException("English Galaxy, страница {$page}: некорректная или изменившаяся пагинация.");
            }

            foreach ($data['words'] as $word) {
                $id = (int) $word['id'];
                if (isset($words[$id])) {
                    throw new RuntimeException("English Galaxy, страница {$page}: повторяется ID {$id}.");
                }
                $words[$id] = $word;
            }

            if (count($words) > $total) {
                throw new RuntimeException("English Galaxy, страница {$page}: получено больше карточек, чем указано в total.");
            }
        }

        if (count($words) !== $total) {
            throw new RuntimeException(sprintf('English Galaxy: неполная выборка. Ожидалось %d карточек, получено %d.', $total, count($words)));
        }

        return ['words' => array_values($words), 'pages' => $pages];
    }

    private function validatePage(mixed $body, int $page): array
    {
        if (! is_array($body)) {
            throw new RuntimeException("English Galaxy, страница {$page}: ожидается объект JSON.");
        }

        $validator = Validator::make($body, [
            'pagination.total' => ['required', 'integer', 'min:0'],
            'pagination.currentPage' => ['required', 'integer', 'min:1'],
            'pagination.lastPage' => ['required', 'integer', 'min:1'],
            'words' => ['present', 'array', 'list', 'max:'.self::PAGE_SIZE],
            'words.*.id' => ['required', 'integer', 'min:1'],
            'words.*.word' => ['required', 'string'],
            'words.*.translation' => ['required', 'string'],
            'words.*.transcription' => ['nullable', 'string'],
            'words.*.level' => ['nullable'],
            'words.*.image' => ['nullable'],
            'words.*.translations' => ['nullable', 'array', 'list'],
            'words.*.translations.*' => ['string'],
            'words.*.studyProgress' => ['nullable', 'integer'],
            'words.*.repeated' => ['nullable', 'integer'],
            'words.*.audio' => ['nullable', 'array', 'list'],
            'words.*.audio.*.url' => ['required', 'string'],
            'words.*.audio.*.accent' => ['nullable', 'string'],
            'words.*.audio.*.gender' => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            $field = $validator->errors()->keys()[0];
            throw new RuntimeException("English Galaxy, страница {$page}: некорректное поле {$field}.");
        }

        return $validator->validated();
    }
}
