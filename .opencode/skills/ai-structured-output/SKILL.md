---
name: AI Structured Output
description: Add or change AI-backed features that return JSON. Use for OpenCode prompts, schemas, normalization, retries, fallbacks, or debugging non-deterministic model output.
---

# AI Structured Output

Use for any new AI feature, prompt change, or JSON parsing bug.

## Read first

- `backend/Services/OpenCode.php` - CLI invocation, JSONL parsing, model/binary resolution, errors.
- `backend/Services/AiService.php` - request entry point for controllers.
- `backend/Services/AiJson.php` - fence/prose extraction, list normalization, schema prompt.
- `backend/Services/Enricher.php`, `ExamGenerator.php`, `ExamGrader.php`, `SpeechEvaluator.php` - existing patterns.
- `AGENTS.md` for config precedence and background-worker rules.

## Contract

- All calls go through `OpenCode::chat()` or `AiService::ask()`. Don't spawn `opencode` directly; the service isolates HOME/XDG and uses the app's own service port.
- `OpenCode::chat()` runs `opencode run --format json -m <model>` with the prompt on stdin, parses JSONL, and returns the **last step's** text. The CLI has no native `response_format`; the `json_mode` option is advisory. Put the schema in the prompt with `AiJson::schemaPrompt($schema)`.
- Model and key: `.env` `OPENCODE_MODEL` wins over `config/ai_config.json`; `OPENCODE_API_KEY` is required for `opencode-go/*`, but not for free `opencode/*` models. Check `OpenCode::lastError()` when a call returns `null`.
- Timeouts: default 300 s; `AiService::ask()` raises PHP's time limit. Pass a tighter timeout only for short interactive features.

## Implementation pattern

1. Define an explicit schema: types, `required`, `enum`, numeric bounds. Use Spanish for user-facing feedback and English for English-learning content.
2. Build a prompt with role, task, constraints, lesson context, and `AiJson::schemaPrompt($schema)`. Truncate context with `str_limit()`; don't send a whole transcript when a section is enough.
3. Loop 2-3 attempts. On each attempt:
   - call `OpenCode::chat($prompt, ['json_mode' => true, 'timeout' => ...])`;
   - decode with `AiJson::decode($raw)` (never raw `json_decode`; models add fences/prose);
   - use `AiJson::toList($decoded, ['questions', 'exercises', 'items', ...])` when expecting a list;
   - normalize and validate every field; accept Spanish/English key variants where appropriate; clamp scores; drop invalid items; whitelist enums.
4. Return a typed result or `null`/`[]`; log the reason through the feature's callback so the UI or worker can show it.
5. Provide a deterministic fallback where possible (`ExamGrader`, `SpeechEvaluator::localResult`, empty exercises). Never write unvalidated AI output to the DB.
6. For batch or long-running work, call from a worker launched by `ProcessRunner`, not a normal request. Short interactive endpoints may run inline with explicit time limits.

## Prompt and parse gotchas

- `AiJson::toList()` treats a single object with `question`, `pregunta`, or `prompt` as a one-item list. Be aware when the expected shape is a single object.
- `AiJson::decode()` returns `mixed`; always check `is_array()` and required keys.
- Model output may be empty, truncated, wrapped in markdown fences, or use alternate key names. Normalize before validating.
- `OpenCode::chat()` discards text from earlier steps. Ask for the final JSON in the same step and keep prompts direct.
- Don't use the AI for deterministic work (true/false normalization, matching, word alignment); do that in PHP and use AI only for interpretation and feedback.
- Keep retries bounded even with free models; each retry is another CLI call.

## Debugging and verification

- `/settings` Test AI; `php bin/doctor.php --ai` for an end-to-end `READY`.
- `storage/tmp/ai_client.log` records model, prompt/reply sizes, seconds, and tokens, but not content.
- Run the feature on one lesson or record, inspect the DB row and worker log, then check the UI.
- Exercise fallbacks in a disposable environment or with a temporary invalid model; don't leave test config or keys behind.
- Verify invalid or empty model replies don't fatal: the feature must return a clear error or a documented fallback.
