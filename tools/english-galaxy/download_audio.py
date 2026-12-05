#!/usr/bin/env python3

from __future__ import annotations

import argparse
import json
import os
import re
import subprocess
import sys
import tempfile
import unicodedata
import wave
from collections import Counter
from dataclasses import dataclass
from pathlib import Path
from urllib.parse import urlsplit


ACCENTS = {'en-am': 'en-US', 'en-br': 'en-GB'}
AUDIO_ORIGIN = 'api-prod-englishgalaxy.e-legion.amdemo.ru'
AUDIO_GATEWAY = 'api-prod-englishgalaxy.proxy-galaxy.com'


@dataclass(frozen=True)
class Recording:
    filename: str
    accent: str
    url: str


def recordings(path: Path) -> list[Recording]:
    data = json.loads(path.read_text(encoding='utf-8-sig'))
    words = data.get('words') if isinstance(data, dict) else data
    if not isinstance(words, list):
        raise ValueError('Ожидается массив карточек или объект с массивом words.')

    result = []
    seen_ids = set()
    for word in words:
        if not isinstance(word, dict) or not isinstance(word.get('word'), str):
            raise ValueError('Карточка должна содержать поля id и word.')
        word_id = str(word.get('id', ''))
        if not re.fullmatch(r'[1-9][0-9]{0,18}', word_id) or word_id in seen_ids:
            raise ValueError('Список содержит некорректный или повторяющийся ID.')
        seen_ids.add(word_id)
        english = unicodedata.normalize('NFKD', word['word'].lower()).encode('ascii', 'ignore').decode()
        slug = re.sub(r'[^a-z0-9]+', '-', english).strip('-')[:100] or 'word'
        tracks = word.get('audio')
        if tracks is None:
            continue
        if not isinstance(tracks, list):
            raise ValueError(f'Карточка {word_id} содержит некорректное поле audio.')

        counts = Counter()
        seen_tracks = set()
        for track in tracks:
            if not isinstance(track, dict) or not isinstance(track.get('url'), str):
                raise ValueError(f'В карточке {word_id} у записи отсутствует audio.url.')
            url = track['url']
            source_accent = track.get('accent')
            if source_accent is not None and not isinstance(source_accent, str):
                raise ValueError(f'В карточке {word_id} у записи некорректный audio.accent.')
            accent = ACCENTS.get(source_accent, 'unknown')
            if (accent, url) in seen_tracks:
                continue
            seen_tracks.add((accent, url))
            counts[accent] += 1
            suffix = '' if counts[accent] == 1 else f'-{counts[accent]}'
            result.append(Recording(f'{word_id}-{slug}-{accent}{suffix}.mp3', accent, url))
    return result


def decode_sample(path: Path, scratch: Path) -> float:
    decoded = scratch / 'sample.wav'
    subprocess.run(['/usr/bin/afconvert', '-f', 'WAVE', '-d', 'LEI16', str(path), str(decoded)],
                   check=True, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE)
    with wave.open(str(decoded)) as pcm:
        seconds = pcm.getnframes() / pcm.getframerate()
    if seconds <= 0:
        raise ValueError('Декодированный MP3 пуст.')
    return seconds


def download(recording: Recording, folder: Path, sample: bool, via_gateway: bool) -> tuple[bool, float | None]:
    target = folder / recording.filename
    if target.is_symlink():
        raise ValueError(f'Путь занят символической ссылкой {target.name}.')
    already_saved = target.is_file() and target.stat().st_size > 0
    if already_saved and not sample:
        return False, None
    with tempfile.TemporaryDirectory(prefix='.download-', dir=folder) as temp:
        scratch = Path(temp)
        if already_saved:
            return False, decode_sample(target, scratch)
        if target.exists():
            raise ValueError(f'Путь занят пустым или неподдерживаемым файлом {target.name}.')

        url = urlsplit(recording.url)
        if url.scheme != 'https' or not url.hostname or url.username is not None or url.password is not None:
            raise ValueError('Ожидается URL HTTPS без учётных данных.')
        if via_gateway and url.netloc == AUDIO_ORIGIN and url.path.startswith('/storage/'):
            url = url._replace(netloc=AUDIO_GATEWAY)

        partial = scratch / recording.filename
        transfer = subprocess.run([
            '/usr/bin/curl', '--disable', '--silent', '--fail', '--location', '--max-redirs', '4',
            '--proto', '=https', '--proto-redir', '=https', '--connect-timeout', '10', '--max-time', '45',
            '--write-out', '%{http_code}', '--output', str(partial), '--', url.geturl(),
        ], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True)
        status = transfer.stdout.strip()
        if status not in ('', '000', '200'):
            raise ValueError(f'HTTP {status}')
        if transfer.returncode != 0 or status != '200':
            raise ValueError(f'ошибка загрузки curl {transfer.returncode}')

        metadata = subprocess.run(['/usr/bin/afinfo', str(partial)], capture_output=True, check=True, text=True)
        if not re.search(r'File type ID:\s*MPG3\b', metadata.stdout):
            raise ValueError('Ответ не является MP3.')
        seconds = decode_sample(partial, scratch) if sample else None
        try:
            os.link(partial, target)
        except FileExistsError:
            return False, seconds
        return True, seconds


def main() -> int:
    parser = argparse.ArgumentParser(description='Скачать озвучку English Galaxy из сохранённого JSON на Mac.')
    parser.add_argument('manifest', type=Path, help='JSON с полями id, word и audio')
    parser.add_argument('--sample', action='store_true', help='Скачать и декодировать по одной записи en-US и en-GB')
    parser.add_argument('--via-gateway', action='store_true', help='Использовать шлюз English Galaxy для исходных ссылок /storage/')
    args = parser.parse_args()
    folder = Path.home() / 'Downloads' / 'English-Galaxy-Audio'
    try:
        tasks = recordings(args.manifest)
        if args.sample:
            samples = {}
            for task in tasks:
                if task.accent in ACCENTS.values():
                    samples.setdefault(task.accent, task)
            if len(samples) != len(ACCENTS):
                raise ValueError('Для проверки нужны записи en-am и en-br.')
            tasks = list(samples.values())
        folder.mkdir(exist_ok=True, mode=0o700)
    except (OSError, ValueError) as error:
        print(error, file=sys.stderr)
        return 1

    downloaded = skipped = 0
    failures = []
    for index, recording in enumerate(tasks, start=1):
        try:
            saved, seconds = download(recording, folder, args.sample, args.via_gateway)
            downloaded += int(saved)
            skipped += int(not saved)
            if seconds is not None:
                print(f'{recording.filename} — декодировано {seconds:.2f} с')
        except (OSError, ValueError, subprocess.CalledProcessError, wave.Error) as error:
            failures.append((recording.url, str(error)))
            if str(error) == 'HTTP 429':
                print(f'Сервер ограничил загрузку. Осталось проверить {len(tasks) - index} записей.')
                break

    files = [file for file in folder.glob('*.mp3') if file.is_file()]
    size = sum(file.stat().st_size for file in files)
    print(f'Скачано {downloaded}, уже было {skipped}, ошибок {len(failures)}.')
    print(f'{folder} — {len(files)} MP3, {size} байт ({size / 1024**2:.2f} МиБ).')
    for url, error in failures:
        print(f'{error} — {url}')
    return int(bool(failures))


if __name__ == '__main__':
    sys.exit(main())
