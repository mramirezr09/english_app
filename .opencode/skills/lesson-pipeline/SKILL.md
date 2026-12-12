---
name: Lesson Pipeline
description: Operate, debug, or extend the MP4-to-transcript-to-enrichment lesson pipeline. Use for lesson processing, ffmpeg or Whisper failures, enrichment, worker logs, and single/batch runs.
---

# Lesson Pipeline

Use this when changing anything between an `.mp4` in `paths.video_dir` and the `lessons` row shown at `/lessons/{id}`, or when a lesson is pending or stuck.

## Read first

- `backend/Services/LessonPipeline.php` - stage order and idempotency.
- `backend/Services/LessonProcessor.php` - which worker and log name each UI action starts.
- `backend/workers/process_lessons.php`, `backend/workers/enrich_lesson.php`.
- `backend/Services/Ffmpeg.php`, `backend/Services/Whisper.php`, `backend/Services/Enricher.php`.
- `backend/Controllers/SyncController.php`, `frontend/views/sync/index.php`, `public/assets/js/sync.js`.
- `AGENTS.md` for config precedence and worker rules.

## Flow

1. `/sync` scans `paths.video_dir` recursively for `.mp4` files and inserts missing rows. `lessons.file_name` is the relative path with `/` (for example `4A/Regla_1.mp4`); the parent folder is the level.
2. `LessonPipeline::processFile()` skips a file when both transcription and explanation exist. `--force` regenerates; if transcription exists but explanation does not, it only runs enrichment.
3. ffmpeg extracts a 16 kHz mono WAV to `storage/tmp/lesson_audio_<md5(file)>.wav`.
4. Whisper saves `lessons.transcription`. The pipeline copies the WAV to `storage/tmp/lesson_audio.wav` for `/settings/test-whisper` and `bin/test_speech.php`, then deletes the per-lesson WAV.
5. `Enricher` stores the Spanish explanation and up to 5 exercises in `lessons.exercises` (JSON). The prompt asks for 5 and accepts at least 3 valid ones. If AI fails, a transcription may remain without enrichment; re-run `enrich_lesson.php`.
6. `/lessons/{id}` reads the row through `App\Models\Lesson`.

## Commands

Run workers from the repo root. File arguments are relative to `paths.video_dir`:

```bash
php backend/workers/process_lessons.php "4A/Regla_1.mp4"
php backend/workers/process_lessons.php "4A/Regla_1.mp4" --whisper-model small
php backend/workers/process_lessons.php "4A/Regla_1.mp4" --skip-enrich --force
php backend/workers/process_lessons.php
php backend/workers/enrich_lesson.php <lesson_id> [--force]
php bin/download-whisper-model.php base [--force]
php bin/doctor.php
```

Browser actions use `LessonProcessor` and `ProcessRunner`. Their logs and locks are `storage/tmp/<name>.log` and `.lock`:

- `process_lessons_all`
- `process_lesson_<md5(file)>`
- `enrich_<lesson_id>`

`/sync` shows recent logs and status. Manual CLI runs write to stdout/stderr instead.

## Config and engine selection

- `whisper.engine`: `auto` prefers whisper.cpp when binary and model exist, otherwise openai-whisper; `whisper_cpp` and `openai_whisper` force one engine.
- `whisper.model` is for video transcription; `whisper.speech_model` is separate (speech practice).
- With `english_only` true and language English, tiny/base/small/medium use `ggml-<model>.en.bin`; otherwise `ggml-<model>.bin` under `whisper.models_dir` (default `storage/models/whisper`).
- `paths.php` is the PHP CLI binary used by workers. Prefer an absolute `paths.video_dir` to avoid cwd surprises.
- `.env` overrides `config/ai_config.json`; `OPENCODE_MODEL` overrides the JSON model.

## Failure triage

- `No hay motor Whisper disponible`: check `WHISPER_BIN`, `WHISPER_ENGINE`, and `php bin/doctor.php`.
- `Falta el modelo ...`: download it with `bin/download-whisper-model.php` or change the engine/model in `/settings`.
- ffmpeg errors: check `FFMPEG_BIN` or PATH; `Ffmpeg::lastError()` appears in the worker log.
- Empty or poor transcription: confirm the WAV was created and run `php bin/test_speech.php` with a short clip; verify the selected model.
- AI enrichment failure: check `/settings` Test AI, `OPENCODE_API_KEY`, `OPENCODE_MODEL`, and `storage/tmp/ai_client.log`.
- Worker appears stuck: read its log. On Windows the PID is `0` and `ProcessRunner` clears a stale lock after about 5 minutes without log changes.
- Do not edit `lessons` rows by hand to "fix" a pipeline; re-run the worker with `--force` or re-enrich.

## Invariants

- Batch work belongs in the worker, not a normal request. The only in-process pipeline path is `/sync/live` SSE.
- Keep processing idempotent: skip completed lessons unless `--force`; don't delete a good transcription during enrichment.
- Use `Shell::run()` for ffmpeg/Whisper commands; don't add raw `proc_open` pipe handling.
- Preserve relative `file_name` paths and levels; video streaming depends on them.
- New stages must update the worker/CLI logs, `/sync` status, and temp-audio cleanup.
- Verify with one real file, then check `/lessons/{id}` and `/settings/doctor` or `php bin/doctor.php`.
