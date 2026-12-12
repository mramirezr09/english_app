---
name: Deploy Ubuntu
description: Deploy or upgrade the app on Ubuntu, run migrations, fix service-user permissions, and execute production smoke tests. Use for releases, systemd, Apache/HTTPS, or deployment failures.
---

# Deploy Ubuntu

Use when releasing to the Ubuntu server or diagnosing a production-only failure.

## Establish the target first

The README documents the current server at `/home/mauricio/.openclaw/workspace/english_app`; examples use `/var/www/english_app`. Verify instead of assuming:

```bash
systemctl cat english_app
systemctl status english_app
pwd
git status --short
```

If the unit name or path differs, use the real one. Don't `git pull` over uncommitted local changes without asking.

## Never overwrite local state

These are runtime/local and gitignored:

- `.env`
- `config/ai_config.json`
- `data/lessons.db`
- `storage/bin`, `storage/models`, `storage/runtime`, `storage/tmp`

Do not copy `.env.example` over an existing `.env`. Create it only when missing. Don't delete `storage/` or run `git clean -fdx`. Back up before upgrading, with the service stopped if it may write during the copy:

```bash
cd <app-dir>
sudo systemctl stop english_app
cp data/lessons.db "data/lessons.db.bak-$(date +%Y%m%d-%H%M)"
cp config/ai_config.json "config/ai_config.json.bak-$(date +%Y%m%d-%H%M)"
# Back up .env separately if it will be edited; never print its contents.
```

## Update and migrate

```bash
git pull
sudo -u www-data php bin/migrate_exams.php
```

Run the migration as the service user only after `data/` and `data/lessons.db` are writable by it; fix ownership first if needed.

- `php bin/setup.php` is for a fresh install or missing base tables; it is not a general migration runner.
- `php bin/migrate_levels.php 4A` is only for legacy flat rows. Confirm the level with the user and back up first.
- `migrate_exams.php` is required on existing databases and is idempotent.

## Permissions and binaries

The service user (usually `www-data`) must be able to write:

- `storage/` recursively, especially `storage/tmp` and `storage/runtime/opencode`
- `data/` and `data/lessons.db`
- `.env` and `config/ai_config.json` if `/settings` should save

```bash
sudo chown -R www-data:www-data storage data
sudo chown www-data:www-data .env config/ai_config.json 2>/dev/null || true
sudo chmod 600 .env
```

The service user must also execute `opencode`, `ffmpeg`, and `whisper-cli` (or the Python `whisper` fallback). If the app lives under `/home/...`, check path traversal with `namei -l <app-dir>`; Apache/AppArmor can block binaries even when Unix permissions look correct.

No `opencode auth login` is needed: the CLI authenticates with `OPENCODE_API_KEY`. The app keeps its isolated HOME/XDG profile in `storage/runtime/opencode`.

Run the checks as the service user:

```bash
sudo -u www-data php bin/doctor.php
sudo -u www-data php bin/doctor.php --ai   # optional, calls the model
```

Fix critical `FAIL` entries before restarting traffic.

## Start and smoke test

```bash
sudo systemctl start english_app
curl -I http://127.0.0.1:8082/
```

Verify in this order:

1. `/` and an existing lesson render stored content.
2. `/settings` Test AI returns `READY`; Test Whisper works.
3. Regenerate AI on an already transcribed lesson.
4. Process exactly one pending video in `/sync`.
5. Generate and take one exam.
6. Voice: `php bin/test_speech.php`, then a browser test on localhost or HTTPS.

Check `/sync` and `/exams` logs. Do not batch-process all videos before the single-video test passes.

## Apache, HTTPS, and systemd

- `public/.htaccess` is the front controller; Apache needs `AllowOverride All` (or the equivalent).
- For microphone access over the network: `sudo bash bin/make-self-signed.sh` (`--yes`, `--force`, `--no-vhost` are supported). It writes `/etc/apache2/sites-available/english-ssl.conf`, enables the required modules, creates a 397-day SAN certificate, and rolls back if `apache2ctl configtest` fails. Use `sudo certbot --apache` for a real domain.
- Typical systemd unit: `User=www-data`, `WorkingDirectory=<app-dir>`, `ExecStart=/usr/bin/php -S 0.0.0.0:8082 -t <app-dir>/public <app-dir>/public/index.php`, `Restart=always`. Prefer `systemctl cat english_app` over replacing an existing unit blindly.
- `start_server.sh` is development-only (`pkill`, `/tmp`); don't use it as the production service.
- PHP needs `pdo_sqlite`, `proc_open`, and `shell_exec`; `curl`/`mbstring` are optional. Without `proc_open`/`shell_exec`, workers and AI calls fail.

## Rollback

- Stop the service, restore the DB/config backups, return to the previous commit, then restart.
- Do not restore the database while the app can write to it.
- Diagnose with `systemctl status english_app`, `journalctl -u english_app`, and `storage/tmp/*.log`.
