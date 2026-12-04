"""Collect file-specific audio credits for a fixed list of Commons titles."""

import argparse
from concurrent.futures import ThreadPoolExecutor
from html.parser import HTMLParser
import json
from pathlib import Path
import re
from time import sleep
from urllib.error import URLError
from urllib.parse import quote, urlencode, urlsplit
from urllib.request import Request, urlopen


ENDPOINT = 'https://commons.wikimedia.org/w/api.php'
USER_AGENT = 'EngApp-dictionary-import/0.1 (https://github.com/eyyup98/back-engapp)'
BATCH_SIZE = 40


class PlainText(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.parts = []

    def handle_data(self, data):
        self.parts.append(data)

    def handle_starttag(self, tag, attrs):
        if tag in {'br', 'div', 'p', 'li'}:
            self.parts.append(' ')


def as_text(html):
    parser = PlainText()
    parser.feed(html)
    return ' '.join(''.join(parser.parts).split())


def reusable_license(url):
    parsed = urlsplit(url)
    return (parsed.scheme in {'http', 'https'} and parsed.hostname == 'creativecommons.org'
            and bool(re.match(r'^/(licenses/by(?:-sa)?|publicdomain/zero)/\d+\.\d+/', parsed.path)))


def file_metadata(page):
    image = next(iter(page.get('imageinfo', [])), {})
    fields = image.get('extmetadata', {})
    values = {key: as_text(data.get('value', '')) for key, data in fields.items()}
    license_url = values.get('LicenseUrl', '')
    source = image.get('descriptionurl')
    license_name = values.get('LicenseShortName')
    attribution = values.get('Attribution') or values.get('Artist')
    if not (source and license_name and attribution and reusable_license(license_url)):
        return None
    return {'source': source, 'license': license_name, 'license_url': license_url,
            'attribution': attribution}


def lookup(titles):
    query = urlencode({
        'action': 'query', 'format': 'json', 'formatversion': 2, 'prop': 'imageinfo',
        'iiprop': 'extmetadata|url', 'iiextmetadatafilter': 'Artist|LicenseShortName|LicenseUrl|Attribution',
        'titles': '|'.join(titles), 'redirects': 1, 'maxlag': 5,
    }, quote_via=quote)
    request = Request(f'{ENDPOINT}?{query}', headers={'User-Agent': USER_AGENT})
    for attempt in range(5):
        try:
            with urlopen(request, timeout=35) as response:
                result = json.load(response)
            if 'error' in result:
                raise RuntimeError(result['error'].get('info', 'Commons API error'))
            data = result['query']
            break
        except (URLError, TimeoutError, RuntimeError) as error:
            if attempt == 4:
                raise RuntimeError(f'Commons lookup failed for batch starting {titles[0]}') from error
            retry_after = getattr(error, 'headers', {}).get('Retry-After', '') if getattr(error, 'headers', None) else ''
            sleep(max(2 ** attempt, int(retry_after) if retry_after.isdigit() else 0))

    aliases = {row['from']: row['to'] for kind in ('normalized', 'redirects') for row in data.get(kind, [])}
    pages = {page['title']: file_metadata(page) for page in data['pages']}
    found = {}
    for title in titles:
        canonical = title
        visited = set()
        while canonical in aliases and canonical not in visited:
            visited.add(canonical)
            canonical = aliases[canonical]
        found[title] = pages.get(canonical)
    return found


def save(path, metadata):
    temporary = path.with_suffix('.tmp')
    temporary.write_text(json.dumps(metadata, ensure_ascii=False, sort_keys=True) + '\n', encoding='utf-8')
    temporary.replace(path)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('titles', type=Path)
    parser.add_argument('output', type=Path)
    args = parser.parse_args()
    titles = sorted(set(json.loads(args.titles.read_text(encoding='utf-8'))))
    metadata = json.loads(args.output.read_text(encoding='utf-8')) if args.output.exists() else {}
    pending = [title for title in titles if title not in metadata]
    batches = [pending[start:start + BATCH_SIZE] for start in range(0, len(pending), BATCH_SIZE)]
    with ThreadPoolExecutor(max_workers=3) as pool:
        for index, batch in enumerate(pool.map(lookup, batches), 1):
            metadata.update(batch)
            if index % 20 == 0:
                save(args.output, metadata)
                print(f'Commons {len(metadata)} / {len(titles)} files checked', flush=True)
    save(args.output, metadata)
    print(f'Commons {sum(bool(metadata[t]) for t in titles)} / {len(titles)} files have reusable audio credits')


if __name__ == '__main__':
    main()
