"""Verify a dictionary import twice in a fresh schema on the local EngApp Compose MySQL."""

import argparse
import json
from pathlib import Path
import re
import subprocess
from uuid import uuid4


BACKEND = Path(__file__).resolve().parents[2]
COMPOSE = BACKEND.parent / 'docker'
BOOTSTRAP = '''
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
'''
PROGRESS = '''
$word = App\\Models\\Word::where('english', 'house')->sole();
$user = App\\Models\\User::factory()->create();
$user->wordProgress()->create(['word_id' => $word->id])->forceFill([
    'shown_count' => 3,
    'answers' => ['en' => ['correct' => 2, 'wrong' => 1]],
    'learned_at' => now(),
    'next_review_at' => now()->addDay(),
    'review_step' => 1,
])->save();
'''
BASELINE_PROGRESS = '''
$user = App\\Models\\User::sole();
$word = App\\Models\\Word::orderBy('id')->skip(20)->firstOrFail();
$user->wordProgress()->create(['word_id' => $word->id])->forceFill(['shown_count' => 2])->save();
'''
SNAPSHOT = '''
$rows = DB::table('words')->orderBy('id')->get();
$progress = DB::table('user_word_progress')->orderBy('id')->get();
$audio = $rows->map(fn ($row) => json_decode($row->audio ?? 'null', true, flags: JSON_THROW_ON_ERROR));
$hash = fn ($value) => hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
echo json_encode([
    'rows' => $rows->count(),
    'unique' => DB::table('words')->selectRaw('count(distinct lower(english)) as n')->first()->n,
    'complete' => $rows->filter(fn ($row) => $row->russian && $row->ipa && $row->level && $row->frequency_rank)->count(),
    'audio' => [
        'en-GB' => $audio->filter(fn ($recordings) => isset($recordings['en-GB']))->count(),
        'en-US' => $audio->filter(fn ($recordings) => isset($recordings['en-US']))->count(),
        'both' => $audio->filter(fn ($recordings) => isset($recordings['en-GB'], $recordings['en-US']))->count(),
    ],
    'starter' => $hash($rows->take(20)->values()),
    'baseline' => $hash($rows->take($baselineSize)->values()),
    'all_words' => $hash($rows),
    'progress_rows' => $progress->count(),
    'progress' => $hash($progress),
], JSON_THROW_ON_ERROR);
'''


def compose(*args, capture=False, stdin=None):
    result = subprocess.run(['docker', 'compose', 'exec', '-T', *args], cwd=COMPOSE,
                            text=True, check=True, input=stdin, stdout=subprocess.PIPE if capture else None)
    return result.stdout.strip() if capture else None


def mysql(sql):
    compose('mysql', 'sh', '-ec',
            'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql --protocol=socket --user=root --batch', stdin=sql)


def php(code, *env):
    return compose(*env, 'backend', 'php', '-r', BOOTSTRAP + code, capture=True)


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def fixture(path, parser):
    source = path.resolve()
    try:
        mounted = source.relative_to(BACKEND).as_posix()
    except ValueError:
        parser.error('the JSONL must be inside the backend repo')
    with source.open(encoding='utf-8') as stream:
        return mounted, [json.loads(line) for line in stream if line.strip()]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('file', type=Path, help='JSONL file inside the mounted Laravel repo')
    parser.add_argument('--baseline', type=Path, help='Load the previous dictionary before the two import runs')
    args = parser.parse_args()
    mounted, words = fixture(args.file, parser)
    baseline_size = 20
    if args.baseline:
        baseline_path, baseline_words = fixture(args.baseline, parser)
        baseline_size = len(baseline_words)
        require(20 < baseline_size < len(words) and words[:baseline_size] == baseline_words,
                'Expected the new JSONL to begin with the complete baseline')
    audio = [word.get('audio') or {} for word in words]
    expected_audio = {locale: sum(locale in recording for recording in audio) for locale in ('en-GB', 'en-US')}
    expected_audio['both'] = sum({'en-GB', 'en-US'} <= recording.keys() for recording in audio)

    account = php("echo DB::selectOne('SELECT CURRENT_USER() AS account')->account;")
    require(re.fullmatch(r'[A-Za-z0-9_][A-Za-z0-9_.-]*@[A-Za-z0-9_.%:-]+', account),
            'Unexpected local MySQL account format')
    user, host = account.split('@', 1)
    database = 'engappdictcheck' + uuid4().hex
    target = f'`{database}`.*'
    grantee = f"'{user}'@'{host}'"
    env = ('-e', 'DB_CONNECTION=mysql', '-e', f'DB_DATABASE={database}', '-e', 'DB_URL=')
    snapshot_code = f'$baselineSize = {baseline_size};' + SNAPSHOT
    import_args = (*env, 'backend', 'php', 'artisan', 'engapp:words:import')

    mysql(f'CREATE DATABASE `{database}` CHARACTER SET utf8mb4;')
    granted = False
    try:
        mysql(f'GRANT ALL ON {target} TO {grantee};')
        granted = True
        connection = json.loads(php("echo json_encode(DB::selectOne('SELECT DATABASE() AS db, VERSION() AS version'));", *env))
        require(connection['db'] == database, 'Refusing to run against any other database')
        print(f"Testing {connection['db']} on MySQL {connection['version']}", flush=True)
        compose(*env, 'backend', 'php', 'artisan', 'migrate', '--force')
        compose(*env, 'backend', 'php', 'artisan', 'db:seed', '--class=StarterWordSeeder', '--force')
        php(PROGRESS, *env)
        starter = json.loads(php(snapshot_code, *env))
        require(starter['rows'] == starter['unique'] == 20 and starter['progress_rows'] == 1,
                'Expected the twenty starter words and one saved progress record')

        baseline = starter
        if args.baseline:
            print('Loading the baseline dictionary before the two import runs', flush=True)
            compose(*import_args, f'/app/{baseline_path}')
            php(BASELINE_PROGRESS, *env)
            baseline = json.loads(php(snapshot_code, *env))
            require(baseline['rows'] == baseline['unique'] == baseline_size and baseline['progress_rows'] == 2,
                    'Baseline dictionary or test progress is incomplete')
            require(baseline['starter'] == starter['starter'], 'Starter words changed during baseline setup')

        compose(*import_args, f'/app/{mounted}')
        first = json.loads(php(snapshot_code, *env))
        require(first['rows'] == first['unique'] == first['complete'] == len(words),
                'Unexpected number of complete headwords')
        require(first['audio'] == expected_audio, 'Imported audio coverage differs from the JSONL')
        require(first['starter'] == starter['starter'], 'Starter words changed during the import')
        require(first['baseline'] == baseline['baseline'], 'Baseline words or IDs changed during the import')
        require(first['progress'] == baseline['progress'], 'User progress changed during the import')

        compose(*import_args, f'/app/{mounted}')
        second = json.loads(php(snapshot_code, *env))
        require(second == first, 'Words, IDs or progress changed during the second import')
        print(json.dumps(second, indent=2), flush=True)
    finally:
        try:
            if granted:
                mysql(f'REVOKE ALL ON {target} FROM {grantee};')
        finally:
            mysql(f'DROP DATABASE `{database}`;')
        print(f'Temporary database {database} removed', flush=True)


if __name__ == '__main__':
    main()
