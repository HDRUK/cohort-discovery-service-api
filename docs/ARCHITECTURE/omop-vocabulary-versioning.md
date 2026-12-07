# OMOP vocabulary versioning (DP-1280)

How versioned OMOP vocabularies work in the API as built so far. Each version has its own database, an atomic swap makes a version live, and the import pipeline builds versions from Athena files. The operator steps are in the runbook, [`docs/RUNBOOKS/dp-1280-omop-vocabulary-switch.md`](../RUNBOOKS/dp-1280-omop-vocabulary-switch.md).

This first release is command-line only and runs in-process on the `db-migration` VM. Later releases in the DP-1280 stack add these, each with their own section here:
- Horizon queueing
- the admin API and browser upload
- append imports
- the vocabulary delta, the impact report and unknown-concept tracking

## Terms

| Term | Meaning |
|---|---|
| Vocabulary | One OMOP vocabulary, such as SNOMED or ICD10: a row in the `vocabulary` table |
| Release | Athena's label for an export, read from the `vocabulary` row whose `vocabulary_id` is `None`, e.g. `v5.0 27-FEB-26` |
| Version | One complete vocabulary snapshot, built from one Athena import |
| Live database | The database named by `DB_OMOP_DATABASE`, which every consumer reads |

## Where the vocabulary lives and who reads it

- **Location.** The vocabulary is on the `omop` connection: a separate database on the same MySQL server as the app database.
- **Cross-database statements.** These run on the default connection and name both databases, so both must be on one server.
- **Collation.** Cloud SQL databases are `utf8mb3_general_ci` and the API connection is `utf8mb4_unicode_ci`. `RefreshLatestDistributionsView::COMPARE_COLLATION` bridges the two.

| Consumer | Tables |
|---|---|
| API (`app/Models/Omop/*`, `OmopController`, `PopulateLocalConceptAncestors`, `BeaconQueryContext`) | `concept`, `concept_ancestor` |
| View builders (`RefreshLatestDistributionsView`, `RefreshDistributionConceptsView`) | `concept` |
| NLP (`project-daphne-nlp/loaders/*.py`) | `latest_distributions` from the app database, `concept_synonym`, level-1 `concept_ancestor` |

The NLP checks a count fingerprint every 300 s (`STORE_REFRESH_TTL`) and reloads when it changes, answering from its previous copy meanwhile.

## Services

All in `app/Services/Vocabulary`.

| Class | Responsibility |
|---|---|
| `VocabularyDatabases` | Names, creates, drops and migrates version databases. Owns the atomic table swap and the `omop-vocabulary` cache lock (`exclusively()`). Refuses to touch the live database or any name outside the version pattern. |
| `VocabularySchema` | Reads tables: row counts, the release, nullable columns, deferrable indexes, empty required tables. `differences()` compares a database with a throwaway one built from `database/migrations_omop`. |
| `AthenaFiles` | Maps Athena file names to tables and checks headers. Reads byte ranges from, and writes files to, the import disk. |
| `VocabularyImportPlanner` | Creates the version row, then plans the import: checks the stored files, builds and migrates the version database, drops the deferrable indexes, writes the chunk plan. |
| `VocabularyChunkLoader` | Reads one chunk's byte range, then loads it and marks it done in one transaction. Rebuilds a table's deferred indexes. |
| `VocabularyImportCoordinator` | Moves an import through its phases. Records chunk failures, retries unfinished work and finalises the version. |
| `VocabularyActivator` | Registers the baseline, runs the activation preflight and swap, recovers an interrupted activation, and rebuilds the views afterwards. |

## Versions and activation

- **One database per version**, named `{prefix}cdm{major}{minor}_v{id}`, e.g. `omop_cdm54_v12`.
  - The name comes from `omop.versions.database_prefix` and `omop.cdm_version`.
  - It's created as utf8mb4 and built by running `database/migrations_omop`, the one canonical schema.
  - The version connection ignores any `url` on the `omop` connection, because a URL's database would override the version's.
- **Baseline.**
  - The first import, or the first activation, registers the vocabulary that's already loaded as a version (`source=baseline`), so it can always be rolled back to.
  - It records estimated row counts from `information_schema.TABLES`, not `COUNT(*)`, so it finishes in seconds on a full vocabulary.
  - Schema differences are stored as a `schema_mismatch` warning.
- **Activation** (`VocabularyActivator::activate`):
  1. Take the lock, then recover any version left `activating` by an interrupted run (below).
  2. Preflight, which refuses to go ahead when:
     - the CDM version differs from the live one
     - the version has no database
     - a managed table is missing
     - `concept` or `concept_ancestor` is empty
     - the schema doesn't conform

     Rolling back to the baseline skips the table and schema checks.
  3. Mark the version `activating`, recording its `previous_status`. Create the outgoing database.
  4. One multi-table `RENAME TABLE` moves the live tables out and the version's tables in.
     - It's atomic and metadata-only.
     - It runs with `lock_wait_timeout = 10`, so it fails with "Nothing was swapped" instead of queueing behind a long read and stalling every new query on the vocabulary.
  5. Update the statuses in one transaction. If that fails, the swap is reversed.
  6. Release the lock, then run `RefreshLatestDistributionsView` and `RefreshDistributionConceptsView`, and rebuild the local `concept_ancestors`.
     - The rebuild fills `concept_ancestors_new` and swaps it in, which prunes stale edges.
     - It holds its own cache lock, so two rebuilds never share the staging table.
- **Rollback** is the same swap, targeting an archived version.
- **Interrupted activation.** If the process dies between steps 3 and 5, the version stays `activating`. The next activation works out what happened from where the tables are:
  - **The version's database still holds the tables:** the swap never ran, so the version goes back to `previous_status`.
  - **The version's database is empty:** the swap ran, so the statuses are written and the rebuilds run.
- **Locking.** The `omop-vocabulary` lock serialises activation and baseline registration. It is a cache lock, so it's only shared between machines that use the same cache store.

## Import pipeline

`app:import-omop-vocabs` copies the recognised files to the import disk (`omop.imports.disk`), creates a `source=cli` version and runs the pipeline. The queue connection defaults to `sync`, so every phase runs in the command's own process.

| Phase | What it does |
|---|---|
| `plan` | `VocabularyImportPlanner::plan()`:<br>- checks headers<br>- records skipped files (CPT4, `*_METADATA`, `PACK_CONTENT`, non-CSV)<br>- rejects fully quoted files<br>- reads the release<br>- creates and migrates the version database<br>- drops the deferrable indexes<br>- writes the chunk plan |
| `load` | Loads byte-range chunks of each file (`VocabularyChunkLoader::load`) |
| `index` | Rebuilds the indexes dropped in `plan`, one chunk per table |
| `finalise` | Records row counts, per-vocabulary counts and warnings, then sets `ready` |

`VocabularyImportCoordinator` moves a chunked phase on once its last chunk is done.

**Loading:**
- **Chunks** are byte ranges of `chunk_size_mb` (default 32).
  - A chunk reads its range plus an overlap.
  - It skips the partial first line, unless it starts at byte 0.
  - It stops at the first newline after its range ends, so every line loads exactly once.
- **Exactly once.** A chunk's rows and its `done` mark in `omop_vocabulary_import_chunks` commit in one transaction on the `omop_import` connection. A failure reported for a chunk that's already done is ignored.
- **Bulk or stream.**
  - If `local_infile` is on, chunks use `LOAD DATA LOCAL INFILE` (tab-separated, `ESCAPED BY ''`, no enclosure).
  - Otherwise they use batched inserts.
  - The version records which method was used.
- **Empty fields load as NULL** for nullable columns.
- **Malformed rows** (the wrong number of tabs) are counted per chunk, with up to 5 samples kept.

**Deferred indexes.**
- The plan drops the primary key and every non-unique index before the load, and records them in `options.deferred_indexes`.
- The `index` phase adds back whatever is missing, so a retry is safe. It has its own timeout, `OMOP_VOCABULARY_INDEX_TIMEOUT_SECONDS` (default 1800).
- Unique indexes other than the primary key are never dropped.

**Resume.** `app:omop-vocabulary-resume` handles an `importing` version whose process died (after you confirm it has stopped), or a `failed` one. It resets unfinished chunks to pending and runs the pipeline again from the interrupted phase.

## Data model

`omop_vocabulary_versions`:

| Group | Columns |
|---|---|
| Identity | `label`, `source` (`baseline` or `cli`) |
| Storage | `database_name`, `source_disk`, `source_prefix`, `files` |
| Import settings | `options`, `load_method` |
| State | `status`, `previous_status`, `phase` |
| Results | `athena_release`, `vocabularies`, `row_counts`, `warnings`, `error` |
| Audit | `created_by`, `activated_by`, `activated_at`, `deactivated_at` |

Allowed status changes (`OmopVocabularyVersionStatus::allowedNext()`):

| From | To |
|---|---|
| `uploading` | `queued`, `failed` |
| `queued` | `importing`, `failed` |
| `importing` | `ready`, `failed` |
| `ready` | `activating` |
| `activating` | `active`, or back to `ready` / `archived` if the swap fails or never ran |
| `active` | `archived` |
| `archived` | `activating` (rollback) |
| `failed` | `queued` (resume) |

`transitionTo()` throws on a disallowed change. Writes that several workers race on use a conditional update scoped by `allowedToBecome($to)`.

`omop_vocabulary_import_chunks` holds:
- **What to load:** `version_id`, `phase` (`load` or `index`), `table_name`, `file`, `range_start`, `range_end`
- **Progress:** `status`, `rows_loaded`, `malformed_rows`, `malformed_samples`, `attempts`, `error`, `started_at`, `finished_at`

## Commands

| Command | Purpose |
|---|---|
| `app:import-omop-vocabs {path} {--label=} {--chunk-size-mb=} {--user=}` | Registers the baseline if needed, then copies a local folder's recognised files to the import disk and builds a new version. Never touches the live tables. |
| `app:omop-vocabulary-list {version?} {--watch} {--interval=5}` | With no argument, lists the versions. With a version: its progress, row counts, warnings, malformed samples and (when ready or active) schema check. `--watch` redraws it until it settles. |
| `app:omop-vocabulary-activate {version}` | Activates or rolls back. Also recovers a version left `activating`. |
| `app:omop-vocabulary-resume {version}` | Resumes a stopped or failed import in this process. |
