"""Freeze the Kaikki fields and Commons metadata used by the dictionary build."""

import argparse
import gzip
import json
import shutil
from pathlib import Path

from build import load_kaikki, load_profiles


def keep_fields(record, names):
    return {name: record[name] for name in names if name in record}


def russian_translations(record):
    return [
        keep_fields(item, ('code', 'lang_code', 'word', 'sense', 'tags'))
        for item in record.get('translations', [])
        if item.get('code', item.get('lang_code')) == 'ru'
    ]


def freeze_entry(entry):
    return {
        **keep_fields(entry, ('word', 'lang_code', 'pos', 'etymology_number')),
        'sounds': [keep_fields(sound, ('ipa', 'audio', 'ogg_url', 'mp3_url', 'tags', 'raw_tags'))
                   for sound in entry.get('sounds', [])],
        'senses': [
            {
                **keep_fields(sense, ('id', 'glosses', 'alt_of', 'form_of', 'tags')),
                'translations': russian_translations(sense),
            }
            for sense in entry.get('senses', [])
        ],
        'translations': russian_translations(entry),
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('data', type=Path, help='Directory with the full source snapshots')
    parser.add_argument('out', type=Path, help='Directory for the compact build snapshots')
    args = parser.parse_args()
    sources = args.data / 'sources'
    profiles, _ = load_profiles(sources / 'CEFRJ_wordlist_ver1.6.zip',
                                sources / 'octanove-vocabulary-profile-c1c2-1.0.csv')
    args.out.mkdir(parents=True, exist_ok=True)

    for name in ('kaikki-English.jsonl.gz', 'kaikki-Russian-English.jsonl.gz'):
        selected = load_kaikki(sources / name, profiles)
        with (args.out / name).open('wb') as file, gzip.GzipFile(fileobj=file, filename='', mode='wb', mtime=0) as stream:
            for entries in selected.values():
                for entry in entries:
                    line = json.dumps(freeze_entry(entry), ensure_ascii=False, separators=(',', ':')) + '\n'
                    stream.write(line.encode('utf-8'))
        print(f'{name}: {sum(map(len, selected.values()))} source entries', flush=True)

    for name in ('commons.json', 'commons-reviewed.json'):
        with (args.data / name).open('rb') as source, (args.out / f'{name}.gz').open('wb') as file:
            with gzip.GzipFile(fileobj=file, filename='', mode='wb', mtime=0) as stream:
                shutil.copyfileobj(source, stream)


if __name__ == '__main__':
    main()
