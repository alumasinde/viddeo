# Viddeo

Viddeo is a browser-based creative studio. It combines a Canva-style graphic design editor and a CapCut-style multi-track video editor with templates, brand kits, AI assistance, background rendering and SaaS subscriptions.

It is written in plain PHP 8.3 (no framework) on MySQL 8. The frontend uses ES modules, Tailwind CSS and Fabric.js. Media is processed with FFmpeg and FFprobe in background workers.

Build status for each module is tracked in [progress.md](progress.md). Architecture, schema, document format and render pipeline are described in [docs/architecture.md](docs/architecture.md).

## Requirements

- PHP 8.3+ with these extensions: `pdo_mysql`, `mbstring`, `fileinfo`, `sodium`, `gd`, `curl`, `intl`
- MySQL 8.0+
- FFmpeg and FFprobe 4.4+
- Composer 2
- Tailwind CSS standalone CLI 3.4 (only needed to rebuild CSS)

## Quick start

```bash
composer install
cp .env.example .env              # set DB_* credentials
php bin/console key:generate
php bin/console migrate --seed    # schema + roles, plans, features, settings
php bin/console user:create-admin --email=admin@example.com --password='change-me-please'

# web server (dev)
php -S 127.0.0.1:8000 -t public public/index.php

# background workers (run in separate terminals or under supervisor/systemd)
php bin/console queue:work --queue=media,default
php bin/console queue:work --queue=render
# every minute from cron:
php bin/console schedule:run
```

Open http://127.0.0.1:8000 and register an account.

### Rebuilding CSS

```bash
tailwindcss -c tailwind.config.js -i resources/css/app.css -o public/assets/css/app.css --minify
```

## Console commands

| Command | Purpose |
|---|---|
| `key:generate` | Writes a new `APP_KEY` to `.env` |
| `migrate [--fresh] [--seed]` | Applies SQL migrations in `database/migrations` |
| `db:seed [--demo]` | Seeds configurable data (idempotent) |
| `user:create-admin` | Creates a super-admin user |
| `queue:work [--queue=a,b] [--once] [--max-jobs=n]` | Runs a background worker |
| `schedule:run` | Recovers stale jobs, queues cleanup, expires subscriptions |
| `storage:cleanup` | Removes temporary files, stale uploads, expired exports and trash |
| `routes` | Lists registered routes |

## Project layout

```
app/Core          framework: container, config, DB, HTTP, router, session, views, queue, storage
app/Controllers   web + JSON API controllers
app/Middleware    session, auth, CSRF, throttle, permissions, security headers
app/Services      domain services (auth, workspaces, entitlements, projects, media, editor documents)
app/Jobs          queue jobs (media processing, cleanup, rendering)
config/           app, database, storage, services, editor
database/         SQL migrations + seeders
public/           front controller and static assets (JS editors, compiled CSS, vendor)
resources/views   PHP templates
routes/           web.php and api.php
storage/          uploads, projects, previews, exports, temporary, logs (git-ignored)
tests/            PHPUnit + HTTP smoke tests
```

## Security

- Every database query uses PDO prepared statements with native (non-emulated) prepares.
- Sessions are stored in the database, regenerated on login and protected with CSRF tokens.
- Passwords are hashed with Argon2id.
- Access is checked per role and per resource. Project, asset and workspace IDs from the client are always verified on the server.
- Uploads are checked by MIME type, size and quota, given random file names, and SVGs are sanitized.
- FFmpeg arguments are built only on the server, from a validated project document. Users can never send commands or file paths.

## Testing

```bash
composer test                  # PHPUnit (uses DB from .env.testing)
./tests/smoke/phase1.sh        # HTTP smoke test against a running server
```

### Automated tests

```bash
DB_DATABASE=viddeo_test php bin/console migrate --seed   # once
vendor/bin/phpunit                                       # unit + integration (uses viddeo_test)
php tests/smoke/render.php mp4                           # real FFmpeg render end to end
```

## Offline AI (no API key)

The editors never depend on AI. Text tools use the built-in offline assistant. For offline auto-captions and voiceovers, install the local speech engines once:

```bash
scripts/install-local-ai.sh            # builds whisper.cpp, downloads Piper + a voice into ~/viddeo-ai
# add the printed LOCAL_* lines to .env, then:
php bin/console ai:provider --slug=local --driver=local --name="Offline speech engines" --capabilities=voice,captions --enable
php bin/console queue:work             # the default queues include "ai"
```

Workspace owners/admins can switch AI tools off on the AI page; the platform-wide switch is the `ai_assistant` feature flag.
