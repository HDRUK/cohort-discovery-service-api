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
| `VersionDatabases` | Names, creates, drops and migrates version databases. Owns the atomic table swap and the `omop-vocabulary` cache lock (`exclusively()`). Refuses to touch the live database or any name outside the version pattern. |
| `SchemaInspector` | Reads tables: row counts, the release, nullable columns, deferrable indexes, empty required tables. `differences()` compares a database with a throwaway one built from `database/migrations_omop`. |
| `AthenaFiles` | Maps Athena file names to tables and checks headers. Owns the one list of managed tables and their columns (`COLUMNS`, `tables()`). Reads byte ranges from, and writes files to, a storage disk. |
| `ImportPlanner` | Creates the version row, then plans the import: checks the stored files, builds and migrates the version database, drops the deferrable indexes, writes the chunk plan. |
| `ChunkLoader` | Reads one chunk's byte range, then loads it and marks it done in one transaction. Rebuilds a table's deferred indexes. |
| `ImportCoordinator` | Moves an import through its stages. Records chunk failures, retries unfinished work and finalises the version. |
| `VersionActivator` | Registers the baseline, runs the activation preflight and swap, recovers an interrupted activation, and rebuilds the views afterwards. |

## Versions and activation

- **One database per version**, named `{prefix}cdm{major}{minor}_v{id}`, e.g. `omop_cdm54_v12`.
  - The name comes from `omop.versions.database_prefix` and `omop.cdm_version`.
  - It's created as utf8mb4 and built by running `database/migrations_omop`, the one canonical schema. The version connection forces `utf8mb4_unicode_ci`, even if the `omop` connection is set to utf8mb3 to match the live database. Otherwise Laravel would add the connection's charset to every `CREATE TABLE`.
  - The schema check compares columns and primary keys, not secondary indexes. The runbook compares indexes with the live database by hand before activation.
  - The version connection ignores any `url` on the `omop` connection, because a URL's database would override the version's.
- **Baseline.**
  - The deployment step `2026_12_07_000002_register_omop_vocabulary_baseline` registers the vocabulary that's already loaded as a version (`source=baseline`), so it can always be rolled back to.
    - It runs `ensureBaseline()` under the vocabulary lock, so it does nothing if a version is already active, or if Cloud Run instances start at the same time.
    - If it fails, for example because a grant is missing, it logs a warning and doesn't stop later deployment steps.
    - The import and activation also call `ensureBaseline()`, so the baseline still gets registered if the deploy couldn't do it.
  - It records estimated row counts from `information_schema.TABLES`, not `COUNT(*)`, so it finishes in seconds on a full vocabulary.
  - Schema differences are stored as a `schema_mismatch` warning.
- **Activation** (`VersionActivator::activate`):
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
  6. Release the lock, then run `RefreshLatestDistributionsView` and `RefreshDistributionConceptsView`, and rebuild the local `concept_ancestors` (`VersionActivator::refreshDependants`).
     - The rebuild fills `concept_ancestors_new` and swaps it in, which prunes stale edges.
     - It holds its own cache lock, so two rebuilds never share the staging table.
     - If a refresh throws, the version is still live. `VocabularyRefreshException` lets the command say so, and `app:omop-vocabulary-activate {version} --refresh` re-runs just the refreshes.
- **Rollback** is the same swap, targeting an archived version.
- **Interrupted activation.** If the process dies between steps 3 and 5, the version stays `activating`. The next activation works out what happened from where the tables are:
  - **The version's database still holds the tables:** the swap never ran, so the version goes back to `previous_status`.
  - **The version's database is empty:** the swap ran, so the statuses are written and the rebuilds run.
- **Locking.** The `omop-vocabulary` lock serialises activation and baseline registration. It is a cache lock, so it's only shared between machines that use the same cache store.

## Import pipeline

`app:import-omop-vocabs` creates a `source=cli` version and runs the pipeline. The files come from one of two places:
- **A local folder** (the default). The recognised files are copied to the import disk (`omop.imports.disk`) under a new prefix, and read from there.
- **A folder on a storage disk** (`--disk=gcs`). The files are read where they are, with ranged reads. Nothing is copied.

Each file's size is recorded when the version is created. Planning, and loading whenever it starts or resumes, refuses a stored file whose size differs. So a copy cut short or a file changed in the bucket can't load partly.

The queue connection defaults to `sync`, so every stage runs in the command's own process.

The import's stages are the version's statuses:

| Status | What happens |
|---|---|
| `planning` | `ImportPlanner::plan()`:<br>- checks headers<br>- records skipped files (`*_METADATA`, `PACK_CONTENT`, non-CSV)<br>- rejects fully quoted files<br>- reads the release<br>- creates and migrates the version database<br>- drops the deferrable indexes<br>- writes the chunk plan |
| `loading` | Loads byte-range chunks of each file (`ChunkLoader::load`) |
| `indexing` | Rebuilds the indexes dropped while planning, one chunk per table |
| `finalising` | Records row counts, per-vocabulary counts and warnings, then moves to `ready` |

`ImportCoordinator` moves to the next stage (`OmopVocabularyVersion::IMPORT_STAGES`) once the current stage's last chunk is done.

**Loading:**
- **Chunks** are byte ranges of `chunk_size_mb` (default 32).
  - A chunk reads its range plus an overlap.
  - It skips the partial first line, unless it starts at byte 0.
  - It stops at the first newline after its range ends, so every line loads exactly once.
- **Exactly once.** A chunk's rows and its `done` mark in `omop_vocabulary_import_chunks` commit in one transaction on the `omop_import` connection. A failure reported for a chunk that's already done is ignored.
- **Bulk or stream.**
  - If `local_infile` is on, chunks use `LOAD DATA LOCAL INFILE` (tab-separated, `ESCAPED BY ''`, no enclosure).
  - Otherwise they use batched plain inserts.
  - The version records which method was used.
  - The chunk being loaded is staged in its own temp directory, and the import connection sets `PDO::MYSQL_ATTR_LOCAL_INFILE_DIRECTORY` to it, so `LOCAL` loads can't read any other file.
- **No silent coercion.** `LOAD DATA LOCAL` reports bad values (too long, not a number) as warnings rather than errors. After a bulk load, any warning fails the chunk with up to 5 sample messages, and its rows roll back. Streamed inserts run in strict mode, so bad values raise an error.
  - The import connection uses emulated prepares. With native prepares, PDO tries `LOAD DATA` through the prepared protocol first, which leaves a warning of its own on every load.
  - The warnings are read with `SHOW COUNT(*) WARNINGS` and `SHOW WARNINGS`, which, unlike `SELECT @@warning_count`, don't clear them first.
- **Empty fields load as NULL** for nullable columns.
- **Malformed rows** (the wrong number of tabs) are counted per chunk, with up to 5 samples kept.

**Deferred indexes.**
- The plan drops the primary key and every non-unique index before the load, and records them in `options.deferred_indexes`.
- The `indexing` stage adds back whatever is missing, so a retry is safe. It has its own timeout, `OMOP_VOCABULARY_INDEX_TIMEOUT_SECONDS` (default 1800).
- Unique indexes other than the primary key are never dropped.

**Resume.** `app:omop-vocabulary-resume` handles a `failed` version, or one still `uploading`, `queued` or in an import stage whose process died (after you confirm it has stopped). It resets unfinished chunks to pending and queues the version again. Where to carry on is read from the chunks rather than stored:
- no chunks → `planning`
- unfinished `loading` chunks → `loading`
- unfinished `indexing` chunks → `indexing`
- otherwise → `finalising`

The plan writes its chunks in the same transaction that completes it, so a plan that died halfway leaves no chunks and is simply planned again.

## Data model

`omop_vocabulary_versions`:

| Group | Columns |
|---|---|
| Identity | `label`, `source` (`baseline` or `cli`) |
| Storage | `database_name`, `source_disk`, `source_prefix`, `files` |
| Import settings | `options`, `load_method` |
| State | `previous_status`. The status itself is a model state (below). |
| Results | `athena_release`, `vocabularies`, `row_counts`, `warnings`, `error` |
| Audit | `created_by`, `activated_by`, `activated_at`, `deactivated_at` |

**Status.** The version's status is held by `hdruk/laravel-model-states`, used exactly as `Collection` uses it:
- `setState()` when the version is created
- the package's `transitionTo()`, `canTransitionTo()`, `isInState()` and `getState()`
- `whereRelation('modelState.state', 'states.slug', …)` to query by status

The slugs are constants on `OmopVocabularyVersion` (`STATUS_*`), and the allowed moves are its `$transitions`, which the package enforces (`transitions_enforced` is on). The slugs are listed in `config/model-states.php` and seeded by `StateSeeder`, which a deployment step runs.

Allowed status changes (`OmopVocabularyVersion::$transitions`):

| From | To |
|---|---|
| `uploading` | `queued`, `failed` |
| `queued` | `planning`, `loading`, `indexing` or `finalising` (a resume carries on where it stopped), `failed` |
| `planning` | `loading`, `failed` |
| `loading` | `indexing`, `failed` |
| `indexing` | `finalising`, `failed` |
| `finalising` | `ready`, `failed` |
| `ready` | `activating` |
| `activating` | `active`, or back to `ready` / `archived` if the swap fails or never ran |
| `active` | `archived` |
| `archived` | `activating` (rollback) |
| `failed` | `queued` (resume) |

Status changes aren't row-locked. The import runs in one process (`sync`), and activation holds the `omop-vocabulary` cache lock. If chunks later run in parallel on Horizon, they should be serialised at the job level (unique jobs or `Redis::funnel`), not with wrappers on the model.

`source` (`SOURCE_BASELINE`, `SOURCE_CLI`) and `load_method` (`LOAD_BULK`, `LOAD_STREAM`) never change once set, so they're plain string columns with constants on the model, not states.

`omop_vocabulary_import_chunks` holds:
- **What to load:** `version_id`, `phase` (the stage the chunk belongs to: `loading` or `indexing`), `table_name`, `file`, `range_start`, `range_end`
- **Progress:** `status` (`OmopVocabularyImportChunk::STATUS_*`: `pending`, `running`, `done`, `failed`), `rows_loaded`, `malformed_rows`, `malformed_samples`, `attempts`, `error`, `started_at`, `finished_at`

A chunk's status is a plain column, not a model state, because the chunk's rows and its `done` mark have to commit in one transaction on the `omop_import` connection. Model states write `model_states` through the default connection, outside that transaction. An import can also have thousands of chunks.

## Commands

| Command | Purpose |
|---|---|
| `app:import-omop-vocabs {path} {--disk=} {--label=} {--chunk-size-mb=} {--user=}` | Registers the baseline if needed, then builds a new version from a local folder (copied to the import disk) or a folder on `--disk`. Never touches the live tables. |
| `app:omop-vocabulary-list {version?} {--watch} {--interval=5}` | With no argument, lists the versions. With a version: its progress, row counts, warnings, malformed samples and (when ready or active) schema check. `--watch` redraws it until it settles. |
| `app:omop-vocabulary-activate {version} {--refresh}` | Activates or rolls back. Also recovers a version left `activating`. `--refresh` re-runs only the refreshes for the live version. |
| `app:omop-vocabulary-resume {version}` | Resumes a stopped or failed import in this process. |

## Logging

Logged with context arrays keyed by `version_id`:
- every status change, including each move between import stages (info)
- the import plan: database, release, chunk count, load method (info)
- a failed chunk (error)
- the table swap: databases, tables moved, duration (info)
- recovery of an interrupted activation (warning)
- a refused activation, and a failed refresh (error)

Individual chunk claims and completions aren't logged. On the VM, these logs only reach GCP if a logging agent ships `storage/logs`.

## Tests

The tests cover version control only: activation, rollback, the preflight checks and recovery of an interrupted activation. They live in `OmopVocabularyActivationTest`, `OmopVocabularyCommandsTest` and `PopulateLocalConceptAncestorsTest`.

- **No seeded vocabulary is changed.** `BuildsVocabularyVersions` builds a throwaway live vocabulary (`omop_test_live`) and each candidate version from `database/migrations_omop`, and seeds a couple of concepts and ancestors into each. Tests never read or change the seeded `omop_test`.
- **Only test databases.** `RefreshDatabaseLite` refuses to start unless the database names end in `_test` and `OMOP_VERSION_DATABASE_PREFIX` ends in `_test_`.
- **The import has no automated tests yet.** CI's MySQL has `local_infile` off, so the bulk-load path can't run there. Import tests, and the CI change they need, are a follow-up ticket. Until then the import is checked by hand with the runbook.
