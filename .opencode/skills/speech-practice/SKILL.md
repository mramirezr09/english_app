---
name: Speech Practice
description: Work on microphone recording, audio upload, Whisper detailed transcription, word alignment, AI pronunciation feedback, and conversation questions. Use for speaking-practice changes or failures.
---

# Speech Practice

Use this for anything in the lesson "Practica Oral" section or the microphone buttons on exercises.

## Read first

- `backend/Controllers/SpeechController.php` - upload validation, pipeline, response contract.
- `backend/Services/SpeechEvaluator.php` - word alignment, AI evaluation, fallback, next question.
- `backend/Services/Whisper.php` (`transcribeDetailed`) and `backend/Services/Ffmpeg.php` (`audioToWav`).
- `public/assets/js/speech.js` - MediaRecorder, upload, rendering.
- `frontend/views/lessons/show.php` - speech section and exercise mic buttons.
- `bin/test_speech.php`, `AGENTS.md`.

## Endpoints

`POST /api/lessons/{id}/speech/evaluate` - `multipart/form-data`:

- `audio` (required): browser recording, max 8 MB, min 1 KB.
- `question`: the prompt read to the student.
- `expected`: optional expected answer. If empty, the request runs in conversation mode.

Success response includes `ok`, `mode`, `heard`, `score`, `chips`, `result`, `next`, `source`, `word_detail`, `engine`, `word_timings`, and `seconds`.

Important distinction: top-level `ok` means the request succeeded, not that the answer was correct. Top-level `score` is the deterministic alignment score in exercise mode; `result.score` is the AI score (or the local fallback score).

`POST /api/lessons/{id}/speech/question` - JSON:

```json
{"lesson_id": 12, "history": [{"question": "...", "heard": "...", "score": 80}]}
```

Conversation state lives only in the browser (`speech.js`), like the tutor. There is no speech table.

Error codes to preserve: `no_lesson`, `no_upload`, `bad_upload`, `too_large`, `too_small`, `whisper_missing`, `whisper_model_missing`, `ffmpeg_missing`, `ffmpeg_failed`, `whisper_failed`, `ai_unavailable`.

## Flow

1. `SpeechController::evaluate()` checks the lesson and upload, then stages the file by magic bytes (WebM, Ogg, FLAC, WAV, M4A, MP3) into `storage/tmp/speech_<hex>.<ext>`.
2. ffmpeg converts it to 16 kHz mono WAV.
3. `Whisper::transcribeDetailed($wav, speechModel, 120)` transcribes. whisper.cpp returns segments and possibly word timings; openai-whisper degrades to plain text (`word_timings=false`, no segments).
4. Exercise mode: `SpeechEvaluator::align($expected, $heard)` tokenizes words and runs Levenshtein alignment, producing `chips` (`ok|wrong|missing|extra`) and a percentage.
5. `SpeechEvaluator::evaluate()` asks the AI for Spanish feedback, corrections, issues, and (in conversation mode) the next question. It retries twice with a 120 s timeout.
6. If the AI fails in exercise mode, `SpeechEvaluator::localResult()` provides deterministic feedback from the alignment. In conversation mode there is no local fallback, so the endpoint returns `ai_unavailable`.
7. Cleanup happens in `finally`. Because `Response::json()` exits and skips `finally`, never start the try/finally before the upload is staged. `sweepStaleUploads()` deletes `speech_*` files older than one hour.

## Config and browser constraints

- `whisper.speech_model` (default `base`, override with `WHISPER_SPEECH_MODEL`) is separate from the video model. `tiny` is fastest for short clips.
- `whisper.engine` applies to both pipelines. With `openai_whisper`, word-level timing is unavailable; don't make the UI require it.
- Browser audio requires a secure context: `localhost` or HTTPS. On the server use `bin/make-self-signed.sh` and `Permissions-Policy: microphone=(self)`.
- The client stops recordings after 60 seconds. Keep `speech.js` `MAX_SECONDS` aligned with server expectations.
- Server `upload_max_filesize`/`post_max_size` must allow the 8 MB limit; otherwise PHP reports `UPLOAD_ERR_INI_SIZE` and the endpoint returns `too_large`.
- The PHP built-in server is single-threaded, so a speech request blocks other pages while Whisper/AI runs. This is intentional for interactive use; don't move it to a worker without reworking the response contract.

## Commands and verification

```bash
php bin/test_speech.php
php bin/test_speech.php path/to/clip.webm
php bin/test_speech.php path/to/clip.webm --model tiny
php bin/doctor.php
```

The default test uses `storage/tmp/lesson_audio.wav`, which is created by processing a lesson video. Test both modes in a browser: an exercise with `expected` and a free conversation without it. Confirm the response JSON, that `storage/tmp` has no leftover `speech_*` files, and that no DB rows were created.

## Invariants

- Don't trust the browser MIME type; validate magic bytes and let ffmpeg determine the real format.
- Keep audio out of the webroot and always clean it up.
- Use `SpeechEvaluator::align()` for exercise scoring; don't replace the deterministic alignment with an AI-only judgment.
- Normalize AI issue types to the allowed set (`pronunciation`, `grammar`, `vocabulary`, `omission`, `fluency`, `other`).
- Escape all model- and Whisper-derived text in `speech.js`; it is untrusted output.
- If you add response fields, update `SpeechController`, `speech.js`, and the success/error rendering together.
- If you change the max upload size, update `MAX_UPLOAD_BYTES`, the UI copy, and the PHP upload limits.
