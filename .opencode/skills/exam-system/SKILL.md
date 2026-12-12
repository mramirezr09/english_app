---
name: Exam System
description: Work on exam question generation, paper building, server-side grading, results, and exam schema changes. Use when adding question types or changing the exam flow.
---

# Exam System

Use this for the question bank, exam generation, attempts, grading, results, or schema changes under `/exams`.

## Read first

- `backend/Controllers/ExamController.php` - routes, attempt lifecycle, scoring.
- `backend/Services/ExamGenerator.php` - AI prompt, allowed types, normalization.
- `backend/Services/ExamProcessor.php` - background worker and log names.
- `backend/Services/ExamBuilder.php` - randomized paper and safe view data.
- `backend/Services/ExamGrader.php` - per-type grading and normalization.
- `backend/Models/Exam.php` - all SQL for questions and attempts.
- `backend/workers/generate_exam.php`.
- `frontend/views/exams/*`, `public/assets/js/exam.js`.
- `bin/setup.php` and `bin/migrate_exams.php` - schema.
- `AGENTS.md` for worker and answer-key rules.

## Routes and flow

- `GET /exams` - dashboard: bank counts, recent attempts, generation logs.
- `GET /exams/generate?scope=lesson|all&ref=<lesson_id>&force=1` - starts a background worker. Only `scope=lesson` uses `ref`; anything else generates for all transcribed lessons.
- `GET /exams/new?scope=lesson|level|mixed&ref=<lesson_id|level>` - builds a random paper and stores an attempt.
- `GET /exams/results/{id}` - detail for a finished attempt.
- `POST /api/exams/grade` - JSON body `{attempt_id: int, answers: {qid: value}}`; returns `{ok, attempt_id, score, passed, redirect}`.

Generation:

1. The lesson must have a transcription.
2. `ExamController::generate()` checks `shell_exec`, writable `storage/tmp`, the configured PHP worker binary, the OpenCode binary, and the API key (unless the model is free).
3. `ExamProcessor` launches `generate_exam.php --lesson <id> [--force]` or `--all [--force]`.
4. Logs are `exam_generate_<lesson_id>` and `exam_generate_all` under `storage/tmp`; `/exams` and `/exams/log?name=<name>` expose them.
5. `ExamGenerator` retries up to 3 times and saves through `Exam::replaceAiQuestions()`, which deletes only rows with `source='ai'`.

Taking and grading:

1. `ExamBuilder` picks random rows for the scope, shuffles MCQ options and `order` words, and stores the full paper in `exam_attempts.paper`.
2. The view receives only `qid`, `type`, `prompt`, `options`, and `points`; never answers.
3. `ExamController::grade()` loads an `in_progress` attempt, grades each paper item with `ExamGrader`, computes the percentage, compares with `exam.passing_score` (default 80), and marks the attempt `finished`.
4. `results` only opens `finished` attempts.

## Question types and grading

Allowed types are `mcq`, `truefalse`, `cloze`, `order`, `translation`, `open`.

- `mcq`: 4 options; `answer` must match one option. The client submits the option index.
- `truefalse`: `answer` is normalized to `true`/`false`; the view shows Verdadero/Falso.
- `cloze`, `translation`: free-text exact match after normalization.
- `order`: `options` are the words; the view shows them scrambled and the student types the full sentence.
- `open`: worth 2 points (others 1); AI rubric returns `score` and `feedback`. If AI is unavailable, the item is `graded=false` and is excluded from the score denominator.

Matching normalization: trim, ASCII transliteration when `iconv` exists, lowercase, strip punctuation, collapse whitespace. `alt_answers` extends accepted answers for non-MCQ/truefalse types. True/false accepts Spanish and English synonyms.

## Schema and commands

Tables: `exam_questions` (`lesson_id`, `level`, `type`, `prompt`, `options`, `answer`, `alt_answers`, `explanation`, `difficulty`, `source`, `created_at`) and `exam_attempts` (`scope`, `scope_ref`, `status`, `total`, `score`, `passed`, `paper`, `details`, `started_at`, `finished_at`).

There is no migration framework. Update both `bin/setup.php` and `bin/migrate_exams.php`; keep statements idempotent. Existing databases need:

```bash
php bin/migrate_exams.php
php bin/doctor.php
```

Generate questions manually:

```bash
php backend/workers/generate_exam.php --lesson 3 --count 12
php backend/workers/generate_exam.php --lesson 3 --force
php backend/workers/generate_exam.php --all --force
```

`--count` clamps to 3..50 and defaults to `exam.questions` (default 12). The AI is asked for `count`, but accepts at least half that many valid questions before saving.

## Invariants

- Never send `answer`, `alt_answers`, or pre-grading `explanation` to the view or JSON paper. `ExamBuilder` intentionally strips them.
- Grade only on the server. Never duplicate answer checks in JS.
- The client sends `qid`s, but always resolve them through the stored attempt paper; don't trust arbitrary question IDs.
- When adding a type, update all of: `ExamGenerator::ALLOWED_TYPES` and schema, `normalizeQuestion()`, `ExamBuilder::paperItem()`, `ExamGrader::grade()`, `exams/take.php`, results rendering, and `exam.js` if input handling changes.
- Keep `replaceAiQuestions()` scoped to `source='ai'` so manual questions survive regeneration.
- `exam.passing_score` and `exam.questions` live in `config/ai_config.json` (or defaults in `AiConfig`); `.env` can override model selection but not these exam settings.
- Free `opencode/*` models don't need a key; `opencode-go/*` models do.
- Verify end-to-end: generate one lesson, open `/exams/new?scope=lesson&ref=<id>`, submit, confirm `/exams/results/{id}`, and inspect the page source for leaked answers.
