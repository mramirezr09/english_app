# AGENTS.md

Language-lesson app for Spanish speakers: PHP 8.1+, SQLite, PHP-rendered views, vanilla JS, ffmpeg + whisper.cpp + OpenCode CLI. There is no Composer/npm install, build step, linter, automated test suite, or CI. Verify changes by running the app and the `bin/*` diagnostics.

## Run and verify

- From the repo root: `php -S localhost:8082 -t public public/index.php`. The `public/index.php` router argument is required for clean URLs and static assets.
- `start_server.sh` is Linux/Bash only (`pkill`, `/tmp`); on Windows use the command above.
- Fresh checkout: copy `.env.example` to `.env` and `config/ai_config.example.json` to `config/ai_config.json`, then run `php bin/setup.php`.
- Existing DB / deploy: `php bin/migrate_exams.php` and `php bin/migrate_chat.php`; legacy flat lessons: `php bin/migrate_levels.php 4A`. Scripts are idempotent.
- Checks: `php -l <file>`; `php bin/doctor.php` (add `--ai` to call the model, `--json` for automation); `php bin/test_speech.php [clip]` for the voice pipeline.
- No test suite: manually exercise `/`, `/sync`, `/settings` (Test AI / Test Whisper), and `/exams`; `/settings/doctor` returns JSON diagnostics.

## Wiring

- Web root is `public/` only. `public/index.php` bootstraps `backend/bootstrap.php` and loads `backend/routes.php`; register new routes there.
- The autoloader maps `App\` to `backend/`, not `src/`: `App\Services\Whisper` => `backend/Services/Whisper.php`. No autoload dump step.
- Router supports only GET/POST/HEAD, with `{id}` and catch-all `{path...}`. Views are in `frontend/views`, referenced with dot paths (`lessons.show`) and default layout `layouts/main`; controller `view()`, `json()`, and `redirect()` call `exit`.
- Follow existing PHP style: `declare(strict_types=1)`, `App\...` namespaces, typed signatures, mostly `final` classes. User-facing copy is Spanish; code identifiers are English.

## Config and data

- Local runtime state is gitignored: `.env`, `config/ai_config.json`, `data/lessons.db`, `storage/{bin,models,runtime,tmp}`. Never commit it. When adding settings, update `AiConfig::defaults()` and the example files.
- Precedence: `.env` values override `config/ai_config.json`; `OPENCODE_MODEL` overrides the JSON model. `Env` loads `.env` for both web and CLI, and those values take precedence over real process environment variables.
- SQLite is accessed directly through PDO (`App\Core\Model`); there is no migration framework. Keep the schema in `bin/setup.php` and `bin/migrate_*.php` in sync and idempotent.
- Videos stay outside the webroot and are streamed by `VideoController` (`/videos/{path}`, HTTP Range + realpath containment). Don't expose the video directory directly.
- `OPENCODE_API_KEY` is required for `opencode-go/*` models; free `opencode/*` models do not need it.

## AI and pipelines

- All AI calls go through `App\Services\OpenCode` / `AiService`, not ad-hoc `opencode` shell calls. It runs `opencode run --format json`, parses JSONL, and isolates HOME/XDG in `storage/runtime/opencode` (own service port, default `28994`).
- The CLI has no `response_format`. Request JSON with `AiJson::schemaPrompt()`, decode with `AiJson::decode()`, normalize the payload, and retry with a fallback; model output is non-deterministic.
- Chat global (`/chat`): hybrid retrieval FTS5 (`lesson_chunks_fts`) + Ollama embeddings (`Services/Retriever`, `Services/Ollama`); generation still goes through `AiService`. Indexing is incremental in `lesson_chunks` (`backend/workers/index_lessons.php`, auto-called by `Enricher`); thematic titles via `Titler` and `retitle_lessons.php`. Never index `exam_questions.answer`.
- Speaking practice: **conversation mode** evaluates the student's own sentence (no expected answer, qualitative `level`); **exercise mode** keeps word alignment and 0-100 scoring. TTS uses Piper (`Services/Piper`, `/api/tts`, cached WAV) with browser `speechSynthesis` fallback; model downloader `bin/download-piper-model.php`.
- Whisper engine: `whisper.engine` = `auto|whisper_cpp|openai_whisper`. When `english_only` is true and the language is English, tiny/base/small/medium use `ggml-<model>.en.bin`; otherwise `ggml-<model>.bin`. Download with `php bin/download-whisper-model.php <model>`.
- Batch transcription/enrichment/exam generation belongs in background workers launched by `LessonProcessor` / `ExamProcessor` via `ProcessRunner`. Logs and locks are `storage/tmp/<name>.{log,lock}` and surface in `/sync` and `/exams`; on Windows the PID is `0` and stale locks expire after ~5 minutes idle.
- The `php -S` server is single-threaded: don't add heavy work to normal request handlers. `/sync/live` (SSE) and the interactive speech-practice endpoints are the deliberate in-process exceptions; they set their own time limits.
- Use `Shell::run()` for foreground child processes; raw `proc_open` pipe handling hangs on Windows with long output. `ProcessRunner` is for detached workers.
- Exam answer keys are server-side only: `ExamBuilder` omits answers from the paper and `ExamGrader` grades. Don't send `answer` / `alt_answers` to views or JS before grading. Lesson exercises still expose answers in `frontend/views/lessons/show.php` (known backlog); don't copy that pattern.

## Reference

- `README.md` covers full setup, Whisper engines, Ubuntu/systemd/Apache deployment, and HTTPS/microphone requirements.
- `PENDING_TASKS.md` tracks implemented work and known gaps. Microphone practice requires localhost or HTTPS (browser secure-context rule).
