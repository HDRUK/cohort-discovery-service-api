# OMOP vocabulary versioning (DP-1280)

How versioned OMOP vocabularies work in the API as built: one database per version, an atomic swap into the live database, the import pipeline, and the review before going live.

Plans, status, reviews, open questions and the original design are in the feature tracker: `cohort-discovery-service-claude-helpers/feature/DP-1280/` (the original version of this doc is `sources/api-architecture.md` there). The operator runbook is [`docs/OPERATIONS/omop-vocabulary-import.md`](../OPERATIONS/omop-vocabulary-import.md).

## Terms

| Term | Meaning |
|---|---|
| Vocabulary | One OMOP vocabulary, such as SNOMED or ICD10: a row in the `vocabulary` table |
| Release | Athena's label for an export, read from the `vocabulary` row whose `vocabulary_id` is `None`, e.g. `v5.0 27-FEB-26` |
| Version | One complete vocabulary snapshot, from a fresh import or an append onto another version |
| Live database | The database named by `DB_OMOP_DATABASE`, which every consumer reads |

## Where the vocabulary lives and who reads it

- It's on the `omop` connection: a separate database on the same MySQL server as the app database. The view builders join across the two databases by name.
- Cloud SQL databases are `utf8mb3_general_ci` and the API connection is `utf8mb4_unicode_ci`. `RefreshLatestDistributionsView::COMPARE_COLLATION` bridges the two.

| Consumer | Tables |
|---|---|
| API (`app/Models/Omop/*`, `OmopController`, `PopulateLocalConceptAncestors`, `BeaconQueryContext`) | `concept`, `concept_ancestor` |
| View builders (`RefreshLatestDistributionsView`, `RefreshDistributionConceptsView`) | `concept` |
| NLP (`project-daphne-nlp/loaders/*.py`) | `latest_distributions` from the app database, `concept_synonym`, level-1 `concept_ancestor` |
| Import review (`VocabularyDeltaCalculator`) | `concept`, and `concept_relationship` for replacements |

The NLP checks a count fingerprint every 300 s (`STORE_REFRESH_TTL`) and reloads when it changes, answering from its previous copy meanwhile.

## Versions and activation

- **One database per version**, named `{prefix}cdm{major}{minor}_v{id}` (e.g. `omop_cdm54_v12`, from `omop.versions.database_prefix` and `omop.cdm_version`). It's created as utf8mb4 and built by running `database/migrations_omop`, the one canonical schema. `VocabularyDatabaseManager` refuses to touch the live database or any name outside that pattern.
- **Baseline.** The deployment step `2026_12_01_000001_register_baseline_vocabulary_version` registers the vocabulary that was already loaded as a version (`source=baseline`), whenever any vocabulary table exists, so it can always be rolled back to. It records estimated row counts (`information_schema.TABLES.TABLE_ROWS`), not `COUNT(*)`, so it finishes in seconds on a full vocabulary and holds the vocabulary lock only briefly.
- **Activation** (`VocabularyVersionActivator`, queued as `ActivateVocabularyVersion`):
  1. Lock and preflight: the CDM version matches, the version has a database, no managed table is missing, and the schema conforms. Rolling back to the baseline skips the table and schema checks.
  2. Create the outgoing database.
  3. One multi-table `RENAME TABLE` moves the live tables out and the version's tables in. It's atomic and metadata-only. It runs with `lock_wait_timeout = 10`, so it fails with "Nothing was swapped" instead of queuing behind a long read (such as an NLP reload) and stalling every new query on the vocabulary.
  4. Update the statuses in one transaction. If that fails, the swap is reversed.
  5. Run `RefreshLatestDistributionsView` and `RefreshDistributionConceptsView`.
  6. Rebuild the local `concept_ancestors` into `_new` and swap it in, which prunes stale edges.
  7. Log the activity.
- **Rollback** is the same swap, targeting an archived version.
- **Locking.** `VocabularyLock` (`Cache::lock('omop-vocabulary')`) is shared by activation and the materialised refresh. The lock is released before the refreshes run, because Laravel cache locks aren't re-entrant. A queued `RefreshLatestDistributionsView` that can't get the lock within `lock_wait_seconds` goes back on the queue for 60s (up to 10 tries) instead of failing, and its uniqueness lock expires after 30 minutes, so a lost job can't block later refreshes.
- **Schema conformance.** `OmopSchemaInspector` compares a database with a throwaway one built from the migrations. It runs at baseline registration (as warnings), as the activation preflight (as a block) and through `app:omop-vocabulary-check-schema`.

## Import pipeline

Imports run as queued jobs on the `vocabulary` queue, on its own Redis connection `redis-vocabulary`, under Horizon's `supervisor-vocabulary`. `LimitVocabularyImportConcurrency` limits how many chunks run at once across instances (`omop.imports.load_concurrency`, default 2). Every job works on one small piece, because production Horizon runs inside Cloud Run containers that can be stopped at any time.

| Phase | What it does | Runs for |
|---|---|---|
| `plan` | Checks headers, records skipped files (CPT4, `*_METADATA`, `PACK_CONTENT`, non-CSV), rejects fully quoted files, reads the release, creates and migrates the version database, drops the deferred indexes and writes the chunk plan (`VocabularyImportPlanner`) | both modes |
| `copy` | Copies the base version by primary-key range (`VocabularyBaseCopier`) | append only |
| `load` | Loads byte-range chunks of each file (`VocabularyChunkLoader`) | both |
| `index` | Rebuilds the indexes dropped in `plan`, one chunk per table | both |
| `finalise` | Records row counts and per-vocabulary counts (`VocabularyVersionFinaliser`) | both |
| `delta` | Compares with the live version (`VocabularyDeltaCalculator`) | both |
| `impact` | Checks the changes against data (`VocabularyImpactAssessor`), then sets `ready` | both |

`VocabularyImportCoordinator` advances the phases. A chunked phase moves on when its last chunk is done. A single-job phase calls `completePhase()`.

**Loading:**
- **Chunks** are byte ranges of `chunk_size_mb` (default 32, settable per version and on retry). A chunk reads its range plus an overlap: an HTTP Range read on GCS, `fseek` locally. It skips the partial first line, unless it starts at byte 0, and stops at the first newline after its range ends, so every line loads exactly once.
- **Exactly once.** A chunk's rows and its `done` mark in `omop_vocabulary_import_chunks` commit in one transaction on the `omop_import` connection (`VocabularyChunkLedger`).
- **Bulk or stream.** If `local_infile` is on, chunks use `LOAD DATA LOCAL INFILE` (tab-separated, `ESCAPED BY ''`, no enclosure). Otherwise they use batched inserts. The version records which.
- **Empty fields load as NULL** for nullable columns. The baseline may hold `''` instead, so comparisons use `NULLIF(x, '')`.
- **Malformed rows** are counted per chunk, with up to 5 samples kept.
- **Append** chunks load into a session `TEMPORARY` table, then upsert into the version table: the incoming row wins, duplicate synonyms are skipped and nothing is deleted. If the incoming release differs from the base's, a `mixed_release` warning is raised.

**Deferred indexes.** The plan drops indexes before the load and records them in `options.deferred_indexes`. The `index` phase adds back whatever is missing (`addMissingIndexes`, so a retry is safe), with its own timeout `OMOP_VOCABULARY_INDEX_TIMEOUT_SECONDS` (default 1800).
- Fresh imports drop the primary key and every non-unique index.
- Append imports keep primary keys for the merge and drop only non-unique indexes. A table with no primary key keeps all its indexes.
- Unique indexes other than the primary key are never dropped.

**Cancel, retry and re-run:**
- **Cancel** during an upload deletes the uploaded objects. During an import, it removes the version's queued jobs, stops its running statements, drops its database and keeps the files for 30 days.
- **Retry** re-plans the unfinished files, optionally with a new chunk size, and re-queues the failed or pending chunks.
- **Re-run** builds a new version from an earlier version's files with a different mode, base or chunk size.

## Review

**Compare (`delta`)** writes one row per change to `omop_vocabulary_concept_changes` and a `delta_summary`:

| Change | Meaning |
|---|---|
| `added` | The concept is new |
| `removed` | The concept is absent. A vocabulary that is entirely absent raises a `vocabulary_dropped` warning |
| `name_changed`, `domain_changed`, `class_changed`, `standard_changed` | That field differs, compared as `CAST(NULLIF(x, '') AS BINARY)` |
| `invalidated` | Became `D` or `U`. The replacement comes from `Concept replaced by` or `Maps to` |
| `revalidated` | Was invalid and is valid again |

If the live database has no `concept` table, every concept counts as `added`. The version records the version it was compared with in `compared_to_version_id`.

**Impact** narrows the changes to concepts in `latest_distributions_materialised` and concept sets, with their collections:

| Severity | Cases |
|---|---|
| high | `missing`: the concept would become unknown |
| medium | `invalidated`, `non_standard`, `domain_changed` |
| low | `name_changed` |

**Activation guard.** `impact_summary.requires_impact_confirmation` is true when there's a high-severity impact, a dropped vocabulary that is used in the data, or an `incomplete_tables` warning (a required table, `concept` or `concept_ancestor`, missing or empty). The activate endpoint then needs `confirm_impact` (422 `impact_confirmation_required`), and the CLI needs `--confirm-impact`. The activator itself doesn't check it.

**Unknown concepts.** Each materialised refresh rebuilds `distribution_unknown_concepts`: distribution concepts that the live vocabulary doesn't know.

**Empty or partial vocabularies.**
- `GET /v1/admin/omop/vocabulary-status` (`LiveVocabularyStatus`) reports the live vocabulary as `empty`, `partial` or `complete`, together with the missing and empty tables, the active version, any import or activation in progress, and `can_append`.
- Append with no base returns 422 `no_base_available`.
- Activating into an empty live database archives nothing.

## Data model

`omop_vocabulary_versions` holds:
- identity and lineage: `label`, `mode`, `base_version_id`, `rerun_of_version_id`, `source`
- storage: `database_name`, `source_disk`, `source_prefix`, `files`
- `options`, `load_method`
- `status`, `phase`
- `athena_release`, `vocabularies`, `row_counts`, `delta_summary`, `impact_summary`, `warnings`, `error`
- audit fields

Allowed status changes (`OmopVocabularyVersionStatus::allowedNext()`):

| From | To |
|---|---|
| `uploading` | `queued`, `cancelled` |
| `queued` | `importing`, `failed`, `cancelled` |
| `importing` | `ready`, `failed`, `cancelled` |
| `ready` | `activating` |
| `activating` | `active`, `archived`, or back to `ready` if the swap fails |
| `active` | `archived` |
| `archived` | `activating` (rollback) |
| `failed` | `queued` (retry), `cancelled` |
| `cancelled` | nothing |

`transitionTo()` throws on a disallowed change. Writes that several workers race on use a conditional update scoped by `allowedToBecome($to)`.

`omop_vocabulary_import_chunks` holds:
- `version_id`, `phase` (`copy`, `load` or `index`), `table_name`, `file`, `range_start`, `range_end`
- `status`, `rows_loaded`, `malformed_rows`, `malformed_samples`, `attempts`, `error`, `started_at`, `finished_at`

## Commands

| Command | Purpose |
|---|---|
| `app:import-omop-vocabs {path} {--mode=fresh} {--base=} {--label=} {--chunk-size-mb=} {--user=} {--sync} {--follow}` | Uploads a local folder's recognised files to the vocabulary disk, creates a `source=cli` version and queues the pipeline. `--sync` runs it in the foreground, `--follow` prints progress. Never touches the live tables. |
| `app:omop-vocabulary-list` | Versions, status and release |
| `app:omop-vocabulary-activate {version} {--sync} {--confirm-impact}` | Activate, or roll back |
| `app:omop-vocabulary-check-schema {version?}` | Schema conformance; exits 1 on any difference |
| `app:omop-vocabulary-watch {version?} {--interval=5}` | Redraws a version's import or activation progress until it settles |
| `app:omop-vocabulary-resume {version}` | Moves an `importing` version whose process died (after confirmation), or a `failed` one, back through `retry()` in this process |

## Uploads

- On GCS, `POST /vocabulary-versions` returns one signed PUT URL per recognised file (`strategy: "signed-put"`), valid for 240 minutes (`OMOP_VOCABULARY_UPLOAD_URL_MINUTES`). The browser uploads straight to the bucket.
- On Cloud Run, signing uses IAM `signBlob`, which needs `roles/iam.serviceAccountTokenCreator`. The bucket needs CORS allowing PUT from the web origin, and a 30-day lifecycle rule.
- Without GCS, the endpoint returns `strategy: "cli"` and the CLI command to run on the API server.

## Endpoints

Every endpoint sits behind the `admin-omop-vocabulary` feature flag (Pennant `EnsureFeaturesAreActive` in `routes/api.php`, 400 while it's off), is admin-only (`OmopVocabularyVersionPolicy`; authorisation is checked before the lookup) and uses the `{message, data}` envelope. The CLI commands ignore the flag.

`/v1/admin/omop/vocabulary-versions`:

| Method | Path | Purpose |
|---|---|---|
| GET | `/` | Paginated list |
| POST | `/` | Create a version and get upload instructions |
| GET | `/{id}` | Detail |
| GET | `/{id}/progress` | For polling |
| POST | `/{id}/complete-upload` | Checks objects and sizes, then queues the pipeline |
| POST | `/{id}/cancel`, `/{id}/retry`, `/{id}/rerun` | Manage an import |
| POST | `/{id}/activate` | 202, then queued; `confirm_impact` when required |
| DELETE | `/{id}` | For `ready`, `archived`, `failed` and `cancelled` versions |
| GET | `/{id}/vocabularies`, `/{id}/changes`, `/{id}/impact`, `/{id}/chunks` | Review data and chunk status |

Also:
- `GET /v1/admin/omop/vocabulary-status`
- `GET /v1/admin/omop/unknown-concepts`

Error codes:
- **409:** `already_active`, `activation_in_progress`, `import_copying`, `not_activatable`, `not_uploading`, `not_cancellable`, `not_retryable`, `not_rerunnable`, `files_expired`, `not_deletable`, each as `{message: "conflict", data: {code, message}}`
- **422:** `missing_files`, `no_vocabulary_files`, `duplicate_files`, `invalid_base`, `no_base_available`, `upload_incomplete`, `impact_confirmation_required`, each as `{message, errors: {code, message, …}}`
