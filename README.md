See [EngApp Study API](docs/study-api.md) for study endpoints and local setup.
See [Dictionary import](docs/dictionary-import.md) to build and import the shared dictionary.

## English Galaxy

English Galaxy populates the shared dictionary. The catalog section «Мои слова» shows personal cards. A shared card becomes «В изучении» when a user adds it to their study list.

Run commands from `docker/`. Apply Laravel migrations before syncing. For the local profile, set `ENGLISH_GALAXY_SYNC_USER_ID=78` and `ENGLISH_GALAXY_TRANSFER_EXPORT` to the original export directory in the backend `.env`. The chosen account can open «Обновить словарь English Galaxy» from its profile. EngApp stores a verified token encrypted with the Laravel app key. A missing or rejected token can be entered in the dialog.

A full fetch saves a snapshot under `back/storage/app/private/english-galaxy/snapshots/`. Each directory contains the original JSON response body for every page, plus `words.csv`, `audio.json` and `levels.json`. EngApp keeps the latest five complete snapshots, including fetches with zero new IDs.

### One-time transfer

With legacy import links in place, the profile runs a preview and reports how many IDs in the original export have levels in the fresh snapshot. After all IDs match, use the snapshot's `levels.json` to prepare a plan. The dry run saves all transfer and archive IDs and a backup in `storage/app/private/english-galaxy/transfers/`.

```bash
docker compose exec -T backend php artisan english-galaxy:transfer-catalog \
  --levels=/app/storage/app/private/english-galaxy/snapshots/SNAPSHOT/levels.json
```

Check the plan and repeat the command with `--apply=/app/storage/app/private/english-galaxy/transfers/TRANSFER/plan.json`. The command verifies the plan and saves a fresh backup before making changes. Set `--from-export` to the original CSV and audio directory when `ENGLISH_GALAXY_TRANSFER_EXPORT` is unset. Level numbers 1–7 map to A0–C2 in order.

### Subsequent updates

Click «Обновить словарь English Galaxy» or run the same sync from the command line. The command uses the configured account's saved token, with a hidden terminal prompt when a token is needed. Use `--prompt-token` to supply a replacement for a CLI run.

```bash
docker compose exec backend php artisan english-galaxy:sync --apply
```

Without `--apply`, the command saves the snapshot and reports the number of new IDs. With `--from-export`, it reads an existing `words.csv` and `audio.json`. Use `--audio-dir` to supply downloaded MP3s from a read-only mount, or set `ENGLISH_GALAXY_AUDIO_DIRECTORY` to a directory visible to the backend. EngApp reuses valid private recordings and downloads missing tracks. Shared recordings use the existing authenticated audio route and the offline study cache.

The same sync downloads illustrations from the original `image` field. Existing cards can be backfilled using just the saved original pages, matched by English Galaxy ID, with the most recent snapshot taking precedence:

```bash
docker compose exec backend php artisan english-galaxy:backfill-images
```

Use `--from-export=/app/storage/app/private/english-galaxy/snapshots/SNAPSHOT` to restrict the backfill to one snapshot. Illustration files are saved in `storage/app/private/english-galaxy-images/` and reused by source URL. Missing and failed images are optional; subsequent syncs retry failed downloads.

<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
