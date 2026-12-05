See [EngApp Study API](docs/study-api.md) for study endpoints and local setup.
See [Dictionary import](docs/dictionary-import.md) to build and import the shared dictionary.

## English Galaxy

Run the export in an interactive terminal. Paste the session token at the hidden prompt. To see the import estimate, replace `42` with the target EngApp account ID.

```bash
cd ~/Projects/engapp/docker
docker compose exec backend php artisan english-galaxy:sync --user=42
```

The command prints the export directory after checking all pages. On the Mac, it is under `back/storage/app/private/english-galaxy`. It contains `words.csv` with the original progress fields, `audio.json` for the whole list, and `favorite-audio.json` for favorites.

To import, apply the backend migrations and rerun the command with `--apply` and the target `--user` ID. Each new English Galaxy ID creates a personal card in the New status, including pairs that also exist in the shared dictionary. Selecting a card in EngApp creates its progress record. Linked IDs keep their word ID, edits and progress. If a new ID matches a different personal card, the import reports the conflict for the user to resolve.

Run the audio downloader on the Mac from `back`. Replace `<export-directory>` with the dated directory name in the printed paths.

```bash
python3 tools/english-galaxy/download_audio.py 'storage/app/private/english-galaxy/<export-directory>/favorite-audio.json' --sample
python3 tools/english-galaxy/download_audio.py 'storage/app/private/english-galaxy/<export-directory>/favorite-audio.json'
```

Use `audio.json` to download the whole list. Files go to `~/Downloads/English-Galaxy-Audio`, and each run skips saved files. If the original media host times out, `--via-gateway` requests the same storage paths through the English Galaxy gateway.

For a saved export, run the command below from `docker`. Use the dated directory name and the target EngApp account ID. The read-only mount supplies MP3s for the new cards. Add `--apply` to run the import after checking the estimate.

```bash
docker compose run --rm --no-deps -T \
  --volume "$HOME/Downloads/English-Galaxy-Audio:/english-galaxy-mp3:ro" \
  backend php artisan english-galaxy:sync --user=42 \
  --from-export='/app/storage/app/private/english-galaxy/<export-directory>' \
  --audio-dir=/english-galaxy-mp3
```

Local recordings use the existing study packet and browser audio cache. EngApp serves the copies from private storage to the card owner. When importing without `--audio-dir`, new cards use the HTTPS recording URLs from the source.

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
