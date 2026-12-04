"""Reproduce the published EngApp dictionary from the pinned sources."""

import argparse
import hashlib
import json
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path
from urllib.request import Request, urlopen

import wordfreq


TOOLS = Path(__file__).resolve().parent
DEFAULT_OUTPUT = TOOLS.parents[1] / 'storage/app/private/dictionary'


def verify(path, expected):
    digest = hashlib.sha256()
    with path.open('rb') as stream:
        for chunk in iter(lambda: stream.read(1024 * 1024), b''):
            digest.update(chunk)
    if digest.hexdigest() != expected:
        raise ValueError(f'SHA-256 mismatch for {path}')
    return path


def download(spec, directory):
    target = directory / spec['file']
    if target.exists():
        return verify(target, spec['sha256'])

    print(f'Downloading {target.name}', flush=True)
    request = Request(spec['url'], headers={'User-Agent': 'EngApp-dictionary-import/0.1'})
    with tempfile.TemporaryDirectory(dir=directory) as work:
        temporary = Path(work) / target.name
        with urlopen(request, timeout=60) as response, temporary.open('wb') as stream:
            shutil.copyfileobj(response, stream)
        verify(temporary, spec['sha256']).replace(target)
    return target


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--out', type=Path, default=DEFAULT_OUTPUT)
    args = parser.parse_args()
    directory = args.out.resolve()
    downloads = directory / 'sources'
    downloads.mkdir(parents=True, exist_ok=True)

    manifest = json.loads((TOOLS / 'release.json').read_text(encoding='utf-8'))
    verify(Path(wordfreq.__file__).parent / 'data/large_en.msgpack.gz', manifest['wordfreq_sha256'])
    sources = {
        key: verify(TOOLS / 'snapshots' / entry['file'], entry['sha256'])
        for key, entry in manifest['snapshots'].items()
    }
    sources.update({key: download(entry, downloads) for key, entry in manifest['downloads'].items()})
    sources['reviewed'] = TOOLS / 'reviewed-words.tsv'

    with tempfile.TemporaryDirectory(prefix='.build-', dir=directory) as work:
        command = [sys.executable, '-B', str(TOOLS / 'build.py'), '--out', work]
        for key, path in sources.items():
            command.extend((f'--{key}', str(path)))
        subprocess.run(command, check=True)
        for name, digest in manifest['output'].items():
            verify(Path(work) / name, digest)
        for name in ('commons-titles.json', 'commons-reviewed-titles.json', 'report.json', 'words.jsonl'):
            (Path(work) / name).replace(directory / name)
    print(f'Verified dictionary: {directory / "words.jsonl"}')


if __name__ == '__main__':
    main()
