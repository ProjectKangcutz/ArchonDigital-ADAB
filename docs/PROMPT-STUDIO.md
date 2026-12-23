# Prompt Studio & Approval Workflow (Stage 9.10)

Stage 9.10 adds a dedicated **Prompt Studio** (`AutoBlog → Prompt Studio`) that separates prompt authoring, review, explicit approval, and article generation for both single-article and Premium bulk workflows.

> **Status note:** Implementation code and Suite 27 (`tests/unit/27-prompt-studio.php`) are included in the v1.0.0 release preparation baseline. The project owner reported **`2265 PASS / 0 FAIL`** on the full local Laragon regression suite prior to the v1.0.0 metadata bump. Browser-based E2E verification in WP Admin and post-bump re-verification must still be recorded before publishing `v1.0.0`.

## 1. Core principles

- **Draft by default:** Every newly created, manually edited, or regenerated prompt starts in `draft` status. Prompts are never auto-approved.
- **Explicit approval & immutable snapshots:** Approving a prompt version writes an immutable JSON snapshot and a canonical SHA-256 hash (`approved_snapshot_hash`) to `adab_prompts`.
- **Automatic approval invalidation:** Any manual edit or regeneration creates a new version row in `adab_prompt_versions`, resets status to `draft`, and clears prior approval/snapshot columns.
- **Fail-closed execution:** Single and bulk execution paths verify workflow scope, authorization, approval status, and snapshot hash integrity (`hash_equals`) before consuming submission tokens or calling any AI provider.
- **Draft-only output:** Articles generated with Prompt Studio snapshots always save as WordPress `draft` posts, never auto-published.
- **Edition gating:** Single-article Prompt Studio is available in Free and Premium (`prompt_studio`). Bulk Prompt Studio templates and batch handoff remain strictly gated behind Premium (`bulk_generation` and `batch_processing`).

## 2. Database schema (v8)

Schema v8 adds two InnoDB tables using the dynamic `$wpdb->prefix`:

- `{$wpdb->prefix}adab_prompts` — master record, workflow scope (`single` | `bulk`), language/style/intent/mode, length targets (`min_words`, `max_words`, optional `min_chars`, `max_chars`), JSON requirements, lifecycle status (`draft`, `approved`, `used`, `archived`), `current_version`, and immutable approval snapshot columns (`approved_version`, `approved_snapshot_hash`, `approved_snapshot_json`, `approved_by`, `approved_at`).
- `{$wpdb->prefix}adab_prompt_versions` — immutable version history with `UNIQUE KEY uq_prompt_version (prompt_id, version_number)`, source (`deterministic`, `ai`, `manual`, `regenerated`), `system_prompt`, `user_prompt`, `combined_preview`, `change_note`, `content_hash`, and `is_approved_snapshot`.

## 3. Prompt generation methods

1. **Deterministic (`PromptEngine::build_deterministic()`):** Builds a structured system/user prompt pair locally with editorial guidelines, SEO/readability constraints, anti-injection delimiters, and length targets.
2. **AI-assisted (`PromptEngine::generate_with_ai()`):** Uses the active `TextGenerationInterface` provider with a strict JSON Schema (`system_prompt`, `user_prompt`), zero retries, zero silent fallback to deterministic output on failure, zeroized decrypted API keys (`sodium_memzero()`), and usage logging (`operation = 'prompt_generation'`).

For `bulk` scope, empty keyword/topic inputs default to `{{keyword}}` and `{{topic}}`. Placeholders are preserved inside the approved snapshot and substituted deterministically only at execution time with angle-bracket delimiters stripped.

## 4. Word & character length controller

`PromptStudio\LengthController` separates **requested targets** from **actual measured output**:

- Presets: `short` (500–700 words), `medium` (900–1200 words), `long` (1400–1800 words), and `custom` (150–6000 words; optional 800–50000 plain-text chars).
- Measurement strips `<script>`, `<style>`, and HTML tags, decodes entities, and counts UTF-8 words and characters.
- Evaluation statuses: `below_min`, `within_target`, `above_max`, and `not_set` (for optional character targets).
- Optional single bounded expansion (`auto_expand_once`): when enabled and the initial article draft falls below `min_words`, at most **1** expansion request is sent (`MAX_EXPANSION_ATTEMPTS = 1`). The resulting draft is re-measured honestly regardless of whether it reaches the target.
- Reports are persisted on generated posts in `_adab_length_validation` alongside `_adab_prompt_id` and `_adab_prompt_snapshot_hash`.

## 5. Single & bulk workflow integration

### Single-article generation (`GeneratePage` / `GenerationService`)
- Operators can select an approved `single` prompt (or hand off directly from Prompt Studio via `?prompt_id=...`).
- If `require_approved_prompt` is set, missing/unapproved/mismatched snapshots fail before token consumption or provider calls.
- Upon successful draft creation, the prompt transitions from `approved` to `used` while keeping its snapshot intact.

### Bulk generation (`BulkPage` / `BatchService` / `BatchWorker`)
- Operators can attach an approved `bulk` prompt as a **shared frozen snapshot** for the entire batch.
- `BatchService::create_batch()` verifies and freezes the snapshot into batch settings and every child job's `payload_json` before consuming the batch token.
- Later edits to the source prompt record never affect already-created or paused/resumed jobs.
- `GenerationService::generate_payload_for_job()` re-verifies the frozen snapshot hash (`hash_equals`) before invoking any AI provider and substitutes `{{keyword}}`/`{{topic}}` per job.

## 6. Security boundaries

- Dedicated capability checks (`manage_adab_content` for Prompt Studio workflows; `manage_adab_settings` for cross-user access).
- Dedicated WordPress nonces on all five `admin_post_adab_prompt_*` actions (`create`, `edit`, `regenerate`, `approve`, `archive`) with PRG redirects.
- Angle-bracket delimiter escaping on untrusted keyword, topic, audience, brand, linking, and research inputs.
- Constant-time hash verification (`hash_equals`) on immutable snapshots; tampered JSON fails closed with `prompt_snapshot_tampered`.
- Decrypted provider keys are wiped in `finally` blocks and never written to logs.
