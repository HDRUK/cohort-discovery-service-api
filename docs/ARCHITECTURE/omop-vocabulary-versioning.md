# OMOP vocabulary versioning (DP-1280)

> **Status: partly built.** PR 1 (versioning core) is implemented: versioned databases, the baseline version, schema conformance checks, atomic activation and rollback, and the refreshes that follow. PR 2 (the import pipeline) and PR 3 (review: delta, impact and unknown concepts) are built as **untested proofs of concept**; see sections [3a](#3a-what-pr-2-built-poc) and [3b](#3b-what-pr-3-built-poc). Browse (PR 4) is still design. This document reviews how the OMOP central vocabulary is stored today and describes the planned replacement: versioned imports, zero-downtime activation and rollback, review before going live, and an admin browser. The step-by-step procedure for operators is in [`docs/OPERATIONS/omop-vocabulary-import.md`](../OPERATIONS/omop-vocabulary-import.md).

## Terms

| Term | Meaning |
|---|---|
| **Vocabulary** | One OMOP vocabulary, such as SNOMED, ICD10 or LOINC. Each one is a row in the `vocabulary` table. |
| **Release** | Athena's label for an export. It is read from the `vocabulary` row whose `vocabulary_id` is `None`, e.g. `v5.0 27-FEB-26`. |
| **Vocabulary version** | One complete vocab snapshot that we have built. It comes either from a fresh import or from an append onto another version. Versions have ids: v1, v2 and so on. |
| **Live database** | The database named by `DB_OMOP_DATABASE` (`omop-full-vocabulary` in cloud). Every consumer reads from it. |

## 1. How it works today

### Where the vocab lives

- The vocab is held on the `omop` connection (`config/database.php`, `DB_OMOP_*`).
- In every environment it is a separate database on the **same MySQL server** as the app database. The view builders depend on this, because they join across the two databases by name.
- Cloud SQL creates both databases as `utf8mb3_general_ci`. The API connection uses `utf8mb4_unicode_ci`, and `RefreshLatestDistributionsView::COMPARE_COLLATION` bridges the two.

### What reads it

| Consumer | Tables | Where |
|---|---|---|
| API | `concept`, `concept_ancestor` | `app/Models/Omop/*`, `OmopController`, `PopulateLocalConceptAncestors`, `BeaconQueryContext` |
| API view builders | `concept` (name, domain, vocabulary, class, standard, code), joined across databases | `RefreshLatestDistributionsView`, `RefreshDistributionConceptsView` |
| NLP | Concept list from the app DB's `latest_distributions`, plus `concept_synonym` and level-1 `concept_ancestor` | `project-daphne-nlp/loaders/*.py` |

- The NLP holds these in memory. Every 300s (`STORE_REFRESH_TTL`) it checks a count fingerprint and reloads if it has changed. While it reloads, it keeps answering from its previous copy.
- Nothing reads `concept_relationship`, `vocabulary`, `domain`, `concept_class`, `relationship` or `drug_strength` at runtime.

### How it is loaded

`app:import-omop-vocabs {path} --truncate --bulk --create-schema …` reads tab-separated `*.csv` files and **truncates and reloads the live tables in place**. In bulk mode it uses `LOAD DATA LOCAL INFILE`. In stream mode it runs batched inserts.

### Problems

1. **Importing breaks live data.** While `concept` is empty or only partly loaded, a `RefreshLatestDistributionsView` run can rebuild `latest_distributions_materialised` from it. That table feeds the Term Directory, the drift report and the NLP concept list.
2. **Nothing is rebuilt after an import.** `latest_distributions`, `distribution_concepts` and the local `concept_ancestors` keep the old names, domains and edges until the next distribution file arrives.
3. **Local ancestor edges only accumulate.** `PopulateLocalConceptAncestors` uses `insertOrIgnore` and never deletes, so edges from old vocabs are never removed.
4. **Concepts missing from the vocab vanish silently.** `latest_distributions` uses an `INNER JOIN` to `concept`. A `concept_id` reported by a custodian but absent from the vocab disappears from the Term Directory and the NLP, and nothing reports it.
5. **Three DDLs disagree:**
   - `database/migrations_omop` covers only `concept` and `concept_ancestor`.
   - `--create-schema` gives `concept` no primary key, stores dates as `varchar` and gets the `drug_strength` columns wrong.
   - `project-daphne-bunny-config/omop/loader.sh` creates no indexes at all.
6. **Malformed rows are dropped without trace.** Stream mode skips them without counting them (`ImportOmopVocabs.php:217-220`).
7. **No versioning.** There is no record of which release is loaded, no rollback, and no audit of who loaded it.
8. **CPT4 is not handled.** Athena ships it separately (see below), and nothing loads or reports it.

### What an Athena export looks like (checked against release `v20260227`)

| File | Rows | Size |
|---|---|---|
| CONCEPT | 7.1M | 968MB |
| CONCEPT_ANCESTOR | 78.8M | 1.7GB |
| CONCEPT_RELATIONSHIP | 43.0M | 2.1GB |
| CONCEPT_SYNONYM | 2.76M | 210MB |
| DRUG_STRENGTH | 2.97M | 158MB |
| VOCABULARY, DOMAIN, CONCEPT_CLASS, RELATIONSHIP | small | – |

- **Unpacked size:** about 5.2GB, roughly five times the release previously loaded.
- **Format:** tab-separated with LF line endings and a header row, dates as `YYYYMMDD`, and consistent column counts.
- **Quote characters:** 2,936 CONCEPT lines and 456 synonym lines contain a `"`. Loading must therefore not treat `"` as a field enclosure; that was the DP-970 fix.
- **Widest fields:** `concept_name` 255, `concept_code` 42, `concept_synonym_name` 1000.
- **Extra files:**
  - `CONCEPT_CPT4.csv` holds the CPT4 codes with blank names. Athena's `cpt4.jar` fills the names in using a UMLS API key.
  - `CONCEPT_METADATA`, `CONCEPT_RELATIONSHIP_METADATA` and `PACK_CONTENT` contain only a header.
  - `cpt4.jar`, `cpt.sh`, `cpt.bat` and `readme.txt` are tooling.
- **Decision: CPT4 is skipped.** It is a US-only, AMA-licensed procedure vocabulary, and the import reports it as skipped.

## 2. Design

### 2.1 One database per version, swapped atomically

- **Consumers don't change.** The live database stays where everything reads, so the API, the view builders and the NLP (`OMOP_DB_NAME`) need no changes.
- **Each version gets its own database,** named `{prefix}cdm{major}{minor}_v{id}`, e.g. `omop_cdm54_v12`.
  - Config: `omop.versions.database_prefix` and `omop.cdm_version`. Each version row also stores its CDM version, so a future CDM upgrade can be told apart.
  - Created with `CREATE DATABASE … CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci`.
  - Reached through a runtime connection, `omop_version`: the `omop` config with `database` overridden.
- **One canonical schema.** A version database gets its tables by running `database/migrations_omop` against it.
  - New `hasTable`-guarded migrations add `vocabulary`, `domain`, `concept_class`, `relationship`, `concept_relationship`, `concept_synonym` and `drug_strength`.
  - These follow the OHDSI CDM v5.4 DDL, with primary keys and the indexes that queries need, including `concept_name` (prefix search) and `concept_code`.
  - `--create-schema` is removed.
- **Activation is one atomic statement.** It is a single multi-table `RENAME TABLE`:
  - every managed live table moves into the outgoing version's database;
  - every table of the target version moves into the live database.

  In MySQL 8 this is all-or-nothing and touches only metadata. It takes milliseconds, and indexes go with the tables. Consumers see either the old vocab or the new one, never a mix.
- **Rollback** is the same operation, targeting an archived version.
- **Nobody renames tables by hand.** Activation and rollback are triggered by `app:omop-vocabulary-activate {version}` or by the admin portal. Both queue `ActivateVocabularyVersion`.
- **Locking.** `Cache::lock('omop-vocabulary')` is held by activation and by both refresh jobs, so a refresh never runs against a half-swapped vocab. Both refresh jobs also become `ShouldBeUnique`, which removes the existing race on the `_new` table.
- **Schema conformance.** `OmopSchemaInspector` compares a database's vocab tables against the canonical schema using `information_schema`. It runs:
  - when the baseline is registered, where differences are stored as warnings;
  - as an activation preflight, where a mismatch blocks activation;
  - on demand, via `app:omop-vocabulary-check-schema [version]`.
- **Baseline.** A deployment step registers the vocab that is already loaded as v1 (`active`, `source=baseline`), recording its release, row counts and schema-check result.
- **Collation.** New version databases are utf8mb4, matching the connection. `COMPARE_COLLATION` stays because the app database remains utf8mb3. Terraform does not change.
- **Retention.** The active version plus 2 archived (configurable). Each version of the Feb-2026 release is expected to take 15–25GB of Cloud SQL storage; measure in dev. Versions are deleted only by an admin action.

### 2.2 Fresh, append, and what changes between releases

**What really changes between releases:**
- **Concepts are almost never physically deleted.** A deprecated concept keeps its row, with `invalid_reason` set to `D` (deleted) or `U` (upgraded) and a `valid_end_date`. An upgraded concept has a `Concept replaced by` relationship to its successor.
- **Domain moves are in-place updates.** For example, a Measurement concept becoming an Observation changes `concept.domain_id`.
- **`concept_ancestor` and `concept_relationship` are recomputed every release.** Their rows come and go.
- **A concept missing from a fresh full export almost always means its vocabulary was not selected in Athena.**

**Modes. You choose by what you have; the diff is the review before going live.**

| Mode | Use it for | Behaviour |
|---|---|---|
| **fresh** | A full new release | The version contains exactly the files. Removals and hierarchy changes come through correctly. |
| **append** | Adding vocabularies, possibly with duplicate rows | Starts as a copy of a **base version** and merges the incoming rows (see below). |

How append merges incoming rows:
- Keyed rows are upserted, and the incoming row wins.
- Duplicate `concept_synonym` rows (same `concept_id`, name and language) are skipped.
- Nothing is deleted.
- If the incoming release differs from the base's release, a **mixed-release warning** recommends a fresh import of a full export, because an upsert cannot prune ancestor rows.

**Chains and re-runs:**
- **Each version is a full snapshot, so patches chain.** A v3 appended onto v2 already contains v2's patch.
  - The base defaults to the newest `ready` or `active` version.
  - The portal warns when the base is not the live version.
  - Deleting a base never breaks the versions built from it.
- **Re-run** builds a new version from an existing version's uploaded files with a different mode, base or chunk size, so nothing has to be uploaded again.

**Diff.** The new version is compared with the active version and stored in `omop_vocabulary_concept_changes`.

| Change | Meaning |
|---|---|
| `added` | The concept is new. |
| `removed` | The concept is absent. Removals are grouped by vocabulary, and a vocabulary that is **entirely absent** gets a prominent warning. |
| `domain_changed`, `name_changed`, `class_changed`, `standard_changed` | That field differs. |
| `invalidated` | The concept became `D` or `U`. The replacement is taken from `Concept replaced by` or `Maps to`. |
| `revalidated` | The concept was invalid and is valid again. |

The summary also records per-vocabulary release changes and row-count deltas for the ancestor, relationship and synonym tables.

**Impact on data.** This is the diff narrowed to concepts in `latest_distributions_materialised` and in concept sets (`concept_set_has_concept`). Each entry lists its collections.

| Severity | Cases |
|---|---|
| high | `missing`: the concept would become unknown, see 2.3 |
| medium | `invalidated`, `non_standard`, `domain_changed`. With `distribution-use-central-domain` on, a concept whose domain changes moves Term Directory tab, and domain filters change. |
| low | `name_changed` |

**Activation guard.** Activation requires `confirm_impact=true` when there are high-severity items, or when a vocabulary used in the data is entirely absent from the new version.

### 2.3 Unknown concepts

- **What it is.** `RefreshLatestDistributionsView::materialiseFromView` also builds `distribution_unknown_concepts`.
  - It uses the same latest-successful `code.distribution` filter, with `LEFT JOIN … WHERE c.concept_id IS NULL`.
  - Columns: `collection_id`, `concept_id`, `reported_description` (the custodian's `OMOP_DESCR`), `category` and `count`.
  - It is swapped in by the same `RENAME` as the main table.
- **When it is rebuilt.** On every refresh, so unknown concepts arriving in new BUNNY results are caught as well as those caused by a vocab change.
- **Where admins see it:**
  - the `missing` items in the impact report, before activation;
  - the version detail page, after activation;
  - a banner on the vocabulary admin page;
  - `GET /v1/admin/omop/unknown-concepts`;
  - the per-collection vocabularies endpoint.

### 2.4 Import pipeline

**Constraint: prod Horizon runs inside the Cloud Run API container** (`docker/start.sh`).
- The container has 2 vCPU and 2GiB of memory, and its disk is held in memory.
- There are several instances, and Cloud Run can stop any of them.

So no job may hold a large file or run for long. Every import job works on one **small byte range** of one file.

**Queue setup:**
- **Queue and connection:** a `vocabulary` queue on its own Redis connection, `redis-vocabulary`, with `retry_after` 660.
- **Supervisor:** `supervisor-vocabulary` with `timeout` 600, `tries` 3 and `memory` 256. The default supervisor never takes this queue.
- **Global concurrency cap:** `Redis::funnel('omop-vocabulary-load')`, default 2, so several Cloud Run instances cannot overload Cloud SQL.

**Chunking:**
- **Chunk size.** Files are split into byte ranges of `chunk_size_mb` (default 32). The size is set per version and can be changed on retry.
- **No pre-scan.** A chunk job reads its range plus a small overlap, using an HTTP Range read from GCS or `fseek` on local disk.
  - It skips the partial first line (unless the range starts at byte 0) and stops at the first newline after the range ends.
  - Every line therefore loads exactly once, and temporary files stay around 32MB.
- **Exactly once.** Each chunk's load and the `UPDATE omop_vocabulary_import_chunks SET status='done'` commit in one transaction. The chunk table is named in full in the app database, from the same session. A worker that is killed rolls back, and the retry starts cleanly.
- **Bulk or stream.** The job checks `SHOW VARIABLES LIKE 'local_infile'`.
  - If it is on, the job runs `LOAD DATA LOCAL INFILE` with tab-separated fields, `ESCAPED BY ''` and no enclosure.
  - If it is off, the job runs batched inserts.
  - The version records which method was used. Enabling the Cloud SQL flag only makes loading faster.
- **Malformed rows** are counted per chunk, with up to 5 samples kept.
- **Append chunks** load into a session `TEMPORARY` table, then upsert or deduplicate into the version table, inside the same transaction.

**Chain.** A `Bus::chain` of `Bus::batch`es (the `job_batches` table already exists):

1. **`PlanVocabularyImport`**
   - Validates headers; the 8 core files are required.
   - Records skipped files: `CONCEPT_CPT4.csv`, `*_METADATA`, `PACK_CONTENT`, and anything that isn't a CSV.
   - Rejects files where every line is wrapped in quotes.
   - Reads the release from VOCABULARY.csv and raises the mixed-release warning when it applies.
   - Creates the version database and runs `migrations_omop` against it.
   - Writes the chunk plan.
2. **`CopyBaseVocabularyChunk` batch** (append only). Runs `INSERT … SELECT` from the base version by primary-key range.
3. **`LoadVocabularyChunk` batch.**
4. **`FinaliseVocabularyVersion`.** Records row counts and per-vocabulary counts.
5. **`ComputeVocabularyDelta` batch,** split by `concept_id` range.
6. **`AssessDistributionImpact`.** Sets the status to `ready`.

There is no separate index step. Indexes come from the DDL and are built as rows load. No FULLTEXT index is added: browse search uses indexed prefix matches.

**Cancel, retry and re-run:**
- **Cancel during upload:** the portal aborts the transfers and the uploaded objects are deleted.
- **Cancel during import:** the batch is cancelled, the version database is dropped and the version is marked `cancelled`. The uploaded files are kept for 30 days so the import can be re-run.
- **Retry** (`chunk_size_mb` optional) re-plans the unfinished files and re-queues the failed or pending chunks.

**`ActivateVocabularyVersion`** runs these steps in order:
1. **Lock and preflight.** Takes the lock and checks schema conformance, that row counts match what was recorded, and that the CDM version matches.
2. **Prepare the outgoing database.** Runs `CREATE DATABASE IF NOT EXISTS` for it.
3. **Swap.** Runs the single `RENAME`.
4. **Update statuses** in one transaction.
5. **Refresh.** Runs `RefreshLatestDistributionsView` (which now also builds the unknown concepts) and `RefreshDistributionConceptsView` synchronously.
6. **Rebuild local ancestors.** Rebuilds `concept_ancestors` into `_new` and swaps it in with `RENAME`, which prunes stale edges.
7. **Log activity.**

**NLP.** It picks up the new release on its next TTL check, within about 5 minutes, because the synonym and ancestor counts change. It serves its previous copy while it reloads, so no reload endpoint is needed.

### 2.5 Data model (app database)

**`omop_vocabulary_versions`**

| Group | Columns |
|---|---|
| Identity and lineage | `id`, `label`, `mode` (`fresh`/`append`), `base_version_id`, `rerun_of_version_id`, `source` (`upload`/`cli`/`baseline`) |
| Storage | `cdm_version`, `database_name`, `source_disk`, `source_prefix`, `files` (json: name, bytes, recognised or skipped) |
| Options | `options` (json: `chunk_size_mb`, `load_concurrency`), `load_method` (`bulk`/`stream`) |
| Status | `status`: `uploading → queued → importing → ready → activating → active → archived`, or `failed`/`cancelled` |
| Content | `athena_release`, `vocabularies` (json), `row_counts` (json), `delta_summary`, `impact_summary` |
| Warnings and errors | `warnings` (json: skipped CPT4, mixed release, schema differences, dropped vocabularies), `error` |
| Audit | `created_by` (null for CLI unless `--user`), `activated_by`, `activated_at`, `deactivated_at`, timestamps |

**Allowed status changes.** `OmopVocabularyVersionStatus::allowedNext()` is the single list of which changes are allowed:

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

Every status write goes through it. When a single model is changing, `OmopVocabularyVersion::transitionTo()` throws `InvalidVocabularyStatusTransition` on a change that isn't allowed. Writes that several workers can race on use a conditional update instead, scoped by `allowedToBecome($to)`, which limits it to the statuses allowed to move to `$to`, so the database decides the winner. `canBeActivated()` and `canBeCancelled()` are read from the same map. This is used instead of `hdruk/laravel-model-states` (which only `Collection` uses): that package keeps state in separate polymorphic tables, and its `setState` can't do a conditional update.

**`omop_vocabulary_import_chunks`**

| Columns |
|---|
| `version_id`, `phase` (`copy`/`load`/`delta`), `table_name`, `file`, `byte_start`, `byte_end`, `status`, `rows_loaded`, `malformed_rows`, `malformed_samples` (json), `attempts`, `error`, `started_at`, `finished_at` |

Progress is bytes done ÷ bytes total, per file and overall.

**Other tables:**
- **`omop_vocabulary_concept_changes`:** `version_id`, `concept_id`, `change_type`, `changed_fields` (json), `vocabulary_id`, the old and new name and domain, and `replacement_concept_id`.
- **`distribution_unknown_concepts`:** see 2.3.

**Authorisation.** `OmopVocabularyVersionPolicy` checks `hasRole('admin')`, following `RegressionTestPolicy`. Every endpoint below is admin-only.

### 2.6 Commands

| Command | Purpose |
|---|---|
| `app:import-omop-vocabs {path} {--mode=fresh} {--base=} {--label=} {--chunk-size-mb=} {--user=} {--sync} {--follow}` | Validates a local directory of unpacked files and uploads the recognised ones to the vocabulary disk. Creates a version with `source=cli`, so it shows as a manual import, and queues the pipeline. `--sync` runs the pipeline in the foreground (local dev) and `--follow` prints progress. **It never touches the live tables.** `--truncate`, `--create-schema`, `--clean-file`, `--table` and `--bulk` are removed. |
| `app:omop-vocabulary-list` | Lists versions, their status and the release they hold. |
| `app:omop-vocabulary-activate {version} {--sync} {--confirm-impact}` | Activates a version or rolls back to one. Queued by default; `--sync` runs it in the foreground. `--confirm-impact` arrives with PR 3. |
| `app:omop-vocabulary-cancel {version}` | Cancels an upload or import. |
| `app:omop-vocabulary-check-schema {version?}` | Checks schema conformance of the live vocabulary, or of a version's database. Exits 1 on any difference. |

### 2.7 Uploads

- **Why signed URLs.** Next.js server actions are capped at 1MB, and neither Next.js nor Laravel should stream gigabytes. The API, acting as its service account, signs a short-lived URL that permits **one PUT of one named object**. The browser uploads straight to GCS with it and holds no credentials.
- **What gets uploaded.** One signed PUT per recognised CSV; the largest is 2.1GB, and GCS allows up to 5TB per PUT. The browser shows progress from XHR `upload.onprogress`. The admin picks the **unpacked** folder, because unpacking a 1.5GB zip on Cloud Run is not viable.
- **Signing on Cloud Run.** There is no key file, so signing goes through IAM `signBlob`. That needs `roles/iam.serviceAccountTokenCreator` for `cloud-run-{env}-cohort-api` on itself. The account's existing `roles/storage.objectUser` covers reading and writing the objects.
- **Bucket.** A `vocabulary-imports/` prefix, or a dedicated bucket, with CORS allowing PUT from the web origin and a 30-day lifecycle rule.
- **Local dev.** With `FILESYSTEM_DISK=local` the create endpoint returns `strategy: "cli"`, and the portal shows the CLI command to run instead.
- **Database user.** The jobs use the existing built-in MySQL user, which already holds `CREATE`, `DROP` and `ALTER`. A dedicated user limited to `omop%` databases is an optional follow-up.

### 2.8 Endpoints

**Conventions:**
- Every endpoint is admin-only.
- Responses use the `{message, data}` envelope.
- Pagination uses `HelperFunctions::resolvePerPage`.

**Vocabulary versions:** `/v1/admin/omop/vocabulary-versions`

> **Built so far:** `GET /`, `POST /`, `GET /{id}`, `GET /{id}/progress`, `GET /{id}/chunks`, `POST /{id}/complete-upload`, `/cancel`, `/retry`, `/rerun`, `/activate` and `DELETE /{id}`, in `OmopVocabularyVersionController` with `OmopVocabularyVersionPolicy` (`viewAny`, `activate`, `manage`); responses are shaped by `VocabularyVersionPresenter`.
> - **Activate** returns 202 with the version unchanged and `error` cleared, then queues `ActivateVocabularyVersion` as the requesting admin. Clients poll `/progress` until the status is `active` or `error` is set.
> - **409 codes:** `already_active`, `activation_in_progress`, `import_copying`, `not_activatable`, `not_uploading`, `not_cancellable`, `not_retryable`, `not_rerunnable`, `files_expired`, `not_deletable`.
> - **422 codes** from the import starter: `missing_files`, `no_vocabulary_files`, `duplicate_files`, `invalid_base`, and `upload_incomplete` from complete-upload.
> - **Delete** is allowed for `ready`, `archived`, `failed` and `cancelled` versions.
> - **Authorisation** is checked before the lookup, so a non-admin gets 403 rather than learning which IDs exist.

| Method | Path | Purpose |
|---|---|---|
| GET | `/` | Paginated list |
| POST | `/` | Create a draft and get upload instructions |
| GET | `/{id}` | Detail |
| GET | `/{id}/progress` | Lightweight endpoint for polling |
| POST | `/{id}/complete-upload` | Checks the objects and sizes, then queues the pipeline |
| POST | `/{id}/cancel` | Cancel an upload or import |
| POST | `/{id}/retry` | Retry; `chunk_size_mb` optional |
| POST | `/{id}/rerun` | New version from the same files |
| POST | `/{id}/activate` | Returns 202; `confirm_impact` optional |
| DELETE | `/{id}` | Only for `failed`, `cancelled` or `archived` versions |
| GET | `/{id}/vocabularies` | Per-vocabulary releases and counts |
| GET | `/{id}/changes` | Paginated diff |
| GET | `/{id}/impact` | Paginated impact on data |
| GET | `/{id}/chunks` | Paginated chunk status |

**Browse.** Defaults to the active version; `?version={id}` reads another version.

| Method | Path | Purpose |
|---|---|---|
| GET | `/v1/admin/omop/vocabularies` | Vocabularies with `concepts`, `standard_concepts`, `concepts_in_data` and `ncollections` |
| GET | `/v1/admin/omop/concepts` | Search: digits match `concept_id`, otherwise an exact `concept_code` or a `concept_name` prefix. Filters and an `in_data` flag. Runs in two phases, as `TermDirectoryService` does. |
| GET | `/v1/admin/omop/concepts/{id}` | Concept, synonyms, relationships, ancestors, and the collections containing it |
| GET | `/v1/admin/omop/concepts/{id}/relationships` | Paginated relationships |
| GET | `/v1/admin/omop/unknown-concepts` | Paginated unknown concepts |
| GET | `/v1/admin/collections/{pid}/vocabularies` | One collection's concepts broken down by vocabulary, plus `unknown_concepts` |

Response shapes are given in `omop-vocabulary-fe-notes.md`.

### 2.9 Existing code to reuse

| Existing code | Reused for |
|---|---|
| `RefreshLatestDistributionsView::materialiseFromView` | The `_new`/`RENAME` swap pattern |
| `TermDirectoryService` phase B | Collection aggregation |
| `Collection::latestSuccessfulConceptResultFile`, `visibleToUser` | Selecting the latest results and the collections a user can see |
| The `Responses` trait | The `{message, data}` envelope |
| `ImportOmopVocabs` | Its DP-970 `LOAD DATA` clauses and stream parser, moved into `app/Services/OmopVocabulary/VocabularyChunkLoader.php` |
| `MinimalOmopSeeder` data | Test fixtures |

## 3. What PR 1 built

| Piece | Where |
|---|---|
| Config: CDM version, version database prefix, lock timings | `config/omop.php` (`OMOP_CDM_VERSION`, `OMOP_VERSION_DATABASE_PREFIX`, `OMOP_VOCABULARY_LOCK_SECONDS`, `OMOP_VOCABULARY_LOCK_WAIT_SECONDS`) |
| Canonical schema: all 9 vocab tables, connection-agnostic so the same migrations build the live database and every version database | `database/migrations_omop/000000`–`000007` |
| Version records | `omop_vocabulary_versions`, `App\Models\OmopVocabularyVersion`, enums `OmopVocabularyVersionStatus` and `OmopVocabularyVersionSource` |
| Create, migrate, drop, list and swap version databases. Refuses to touch the live database or any name that isn't `{prefix}cdm{nn}_v{id}` or a schema reference | `App\Services\OmopVocabulary\VocabularyDatabaseManager` |
| Schema conformance, compared against a throwaway database built from the migrations | `OmopSchemaInspector` |
| Baseline registration | `BaselineVocabularyRegistrar`, queued by the deployment step `2026_12_01_000001_register_baseline_vocabulary_version` via `RegisterBaselineVocabularyVersion`, and run on demand by activation |
| Activation and rollback | `VocabularyVersionActivator`, `ActivateVocabularyVersion` job |
| Lock shared by activation and the materialised refresh | `VocabularyLock` |
| `RefreshLatestDistributionsView` waits for the lock and is `ShouldBeUniqueUntilProcessing` | `app/Jobs/RefreshLatestDistributionsView.php` |
| `PopulateLocalConceptAncestors` rebuilds into `concept_ancestors_new` and swaps it in, pruning stale edges | `app/Jobs/PopulateLocalConceptAncestors.php` |

Notes on the implementation:

- **Only the materialised refresh takes the lock.** `distribution_concepts` and `latest_distributions` are views that reference the live tables by name, so they follow a swap automatically. `RefreshDistributionConceptsView` is still re-run after activation, but it doesn't need the lock.
- **Activation releases the lock before running the refreshes,** because Laravel cache locks aren't re-entrant.
- **The preflight is relaxed for the baseline.** Rolling back to the baseline skips the "all tables present" and schema checks: it is whatever was live before, and it must stay restorable.
- **If the status update fails after the swap,** the swap is reversed. If the reversal also fails, a critical log entry records both database names.
- **Activation is audited in two places.** An activation requested through the API is logged with the activity logger (`omop_vocabulary`, `processed`, `action: activation_requested`), and the version row records `activated_by` and `activated_at`. CLI activations only set the row fields.

## 3a. What PR 2 built (POC)

PR 2 is a proof of concept. The code is complete enough for the FE to build against and for a local CLI import to run end to end, but it is **not tested to merge standard**.

| Piece | Where |
|---|---|
| Statuses `uploading`, `queued`, `importing`, `failed`, `cancelled`; phases `plan`, `copy`, `load`, `finalise`; modes; load methods | `app/Enums/OmopVocabulary*` |
| Import columns on versions (mode, lineage, phase, files, options, load method, per-vocabulary counts) and the chunk ledger | migrations `2026_12_02_100000`, `2026_12_02_100001`; `OmopVocabularyImportChunk` |
| Queue `vocabulary` on Redis connection `redis-vocabulary` (`retry_after` 660), Horizon `supervisor-vocabulary` (timeout 600, 256MB) | `config/queue.php`, `config/horizon.php`, `config/omop.php` (`imports.*`) |
| File recognition, header checks, CPT4 and metadata skipping | `VocabularyFileCatalogue` |
| Uploaded files on the configured disk; signed PUT URLs and byte-range reads on GCS, `fseek` locally | `VocabularyFileStore` |
| Byte-range line splitting: a chunk owns every line that starts inside its range | `VocabularyChunkReader` |
| Loading a chunk with `LOAD DATA LOCAL` or batched inserts, malformed-row counting, append staging and merge; rows and the chunk's `done` mark commit together | `VocabularyChunkLoader`, `VocabularyChunkLedger` |
| Append: copying the base version by key range | `VocabularyBaseCopier` |
| Planning, phase advance, failure, retry (with re-splitting), cancel, delete | `VocabularyImportPlanner`, `VocabularyImportCoordinator`, `VocabularyVersionFinaliser` |
| Jobs | `RunVocabularyImport`, `ProcessVocabularyImportChunk` (with `LimitVocabularyImportConcurrency`), `FinaliseVocabularyVersion` |
| Creating versions from the portal, the CLI or a re-run | `VocabularyImportStarter` |
| CLI | `app:import-omop-vocabs` rewritten: uploads, queues and never touches live |
| Activation refused while an append is copying its base | `VocabularyVersionActivator`, `OmopVocabularyVersion::appendIsCopying()` |

**Outstanding before PR 2 can merge:**

- **Tests.** `tests/Feature/OmopVocabularyImportTest.php` covers the pipeline but hasn't had a clean run: the two fresh-import cases failed on their last run and haven't been investigated. Endpoint and CLI tests don't exist yet.
- **GCS paths have never run.** Signed upload URLs (`signBlob` on Cloud Run) and HTTP Range reads exist only in `VocabularyFileStore` and need trying in dev against the real bucket.
- **The infra PR.** `roles/iam.serviceAccountTokenCreator` for the API service account, bucket CORS and the 30-day lifecycle rule (section 2.7).
- **Full-size performance.** Only small fixtures have been loaded. Timings, load method and database size for the real Feb-2026 export still need recording in the runbook.
- **The stack repo's `vocab-import.sh`** still passes the removed `--truncate`, `--bulk`, `--create-schema`, `--clean-file` and `--table` options.

**Behaviour to know about:**

- **Empty fields load as NULL** for nullable columns. The importer this replaces loaded `''`, so baseline data still holds `''` where new versions hold NULL. Comparisons between them must normalise with `NULLIF(x, '')`.
- **The import connection** (`omop_import`) is the default connection's config plus `MYSQL_ATTR_LOCAL_INFILE`, so chunk rows in a version database and the chunk's ledger row in the app database commit in one transaction.
- **With `--sync`** (or `OMOP_VOCABULARY_QUEUE_CONNECTION=sync`), every job runs inline and the concurrency limit is skipped.

## 3b. What PR 3 built (POC)

Imports now run two more phases after `finalise`: `delta`, then `impact`. The version only becomes `ready` after both.

| Piece | Where |
|---|---|
| Phases `delta` and `impact`; `VocabularyImportCoordinator::completePhase()` advances non-chunked phases and sets `ready` at the end | `OmopVocabularyImportPhase`, `VocabularyImportCoordinator` |
| Concept changes against the live vocabulary: `added`, `removed`, `name_changed`, `domain_changed`, `class_changed`, `standard_changed`, `invalidated` (with its `Concept replaced by` or `Maps to` replacement) and `revalidated` | `VocabularyDeltaCalculator`, `ComputeVocabularyDelta`, table `omop_vocabulary_concept_changes` |
| `delta_summary`, per-vocabulary old → new release and counts, `vocabulary_dropped` warnings, `compared_to_version_id` | `VocabularyDeltaCalculator` |
| Impact on data: changes to concepts in `latest_distributions_materialised` or concept sets, with severity and collections | `VocabularyImpactAssessor`, `AssessVocabularyImpact`, table `omop_vocabulary_concept_impacts` |
| `impact_summary` with `requires_impact_confirmation` (any high-severity impact, or a dropped vocabulary used in data) | `VocabularyImpactAssessor` |
| Confirmation before activating: `confirm_impact` on the endpoint (422 `impact_confirmation_required`), `--confirm-impact` on `app:omop-vocabulary-activate` | `OmopVocabularyVersionController`, `ActivateOmopVocabularyVersion` |
| Distribution concepts the live vocabulary doesn't know, rebuilt with every materialised refresh | `RefreshLatestDistributionsView::materialiseUnknownConcepts()`, table `distribution_unknown_concepts` |
| Endpoints `GET /{id}/vocabularies`, `/{id}/changes`, `/{id}/impact`, `GET /v1/admin/omop/unknown-concepts`; `unknown_concepts` count on the active version | `OmopVocabularyVersionController`, `OmopUnknownConceptController`, `VocabularyVersionPresenter` |

**No or partial vocabulary data.** An environment may have no vocabulary at all, or only some tables (older environments loaded just `concept` and `concept_ancestor`). This is handled as follows:

- **`GET /v1/admin/omop/vocabulary-status`** (`LiveVocabularyStatus`) reports the live vocabulary as `empty` (no `concept` table or no concepts), `partial` (a required table missing or empty; `drug_strength` is optional) or `complete`. It also returns the missing and empty tables, the active version, whether an import or activation is in progress, and `can_append`.
- **The baseline** is still registered whenever any vocabulary table exists, so a partial live vocabulary stays restorable. It now carries an `incomplete_tables` warning alongside any `schema_mismatch`.
- **Every finalised version** gets an `incomplete_tables` warning if a required table is missing or empty, for example a header-only file. That warning makes `requires_impact_confirmation` true.
- **The delta** treats a live database without `concept` as empty: every incoming concept is `added`, nothing is `removed`, and no vocabulary is reported as dropped.
- **Append with nothing to append onto** returns 422 `no_base_available`, pointing the admin at a fresh import.
- **Activating into an empty live database** needs no baseline: the swap moves the version's tables in and archives nothing.

**Outstanding before PR 3 can merge:**

- **Tests.** None written. A local smoke import reached `ready` with a delta and impact, and the new endpoints were exercised by hand.
- **Full-size performance.** Each change type is one unchunked `INSERT … SELECT` across the live and version databases. At full Athena size (about 7M concepts) these may need chunking by `concept_id` range to stay inside the 600-second job timeout.
- **Stale reviews.** The delta compares with whichever version was active when the import finished (`compared_to_version_id`). If a different version is activated afterwards, the review is out of date. Nothing recomputes it or warns yet.
- **The activation guard is endpoint and CLI only.** `VocabularyVersionActivator` itself doesn't check `requires_impact_confirmation`.

**Behaviour to know about:**

- **Comparisons normalise empty values and ignore collation.** Fields are compared as `CAST(NULLIF(x, '') AS BINARY)`, so the baseline's `''` matches a new version's NULL, case-only renames count as `name_changed`, and the utf8mb3 live database compares cleanly with utf8mb4 version databases.
- **A live database without a `vocabulary` table** (an older baseline) gives `old_release: null` rather than failing.
- **`missing` impacts only cover concepts the live vocabulary knows,** because `latest_distributions_materialised` inner-joins `concept`. Concepts already unknown are in `distribution_unknown_concepts` instead.

## 4. Delivery

PRs are branched off `dev` as `feature/DP-1280-*`, in this order:

1. **Versioning core.**
   - The full `migrations_omop` schema.
   - The version and chunk tables.
   - `VocabularyDatabaseManager`.
   - `OmopSchemaInspector`.
   - The baseline deployment step.
   - Activation and rollback.
   - Locking.
   - Refresh after activation, including pruning the local ancestors.
2. **Import pipeline.**
   - The source abstraction.
   - The byte-range chunk loader.
   - The queue and supervisor.
   - Fresh and append modes.
   - The rewritten command.
   - Cancel, retry and re-run.
   - The version endpoints and signed uploads.
3. **Review.** Delta, impact, the activation guard and unknown concepts.
4. **Browse.** The browse endpoints and the per-collection vocabularies endpoint.
5. **Infra.**
   - `serviceAccountTokenCreator`.
   - Bucket CORS and lifecycle.
   - Optionally `local_infile`.
   - Check Cloud SQL storage headroom.

### Follow-up tickets

1. **OMOP endpoints have no authorisation.** `GET /v1/omop/concept/{id}` returns every collection's distributions and names to any logged-in user. `searchConcepts` does not check `collections[]` against what the caller can see.
2. **`retry_after` is shorter than the Horizon timeout.** `config/queue.php` sets `retry_after` to 90, below Horizon's 300s timeout on the default queue, so long jobs can run twice.
3. **The stack repo's `vocab-import.sh` uses removed flags.** It needs to move to the new command.
4. **`cohort-discovery-service-docs` is wrong** in three places:
   - the command name;
   - the NLP env vars (`DB_NAME` and `OMOP_VIEW`, and the TTL);
   - the omop-lite advice.
5. **Retire unused code:** `DistributionConcept`, `DistributionConceptViewSeeder`, `AddFullTextIndexToOmopConcepts` and `DB_OMOP_CONNECTION`.
6. **Show the admin activity log in the portal.**
7. **Optional NLP change:** add the `None` release to the NLP fingerprint.

## 5. Testing

Write the regression test first, then the happy path. Run only the affected tests locally with `php artisan test --filter=OmopVocabulary`. CI runs the full suite.

**Versioning core.** These run against real version databases on the CI MySQL.
- Activation swaps the tables, and the old version is archived with its tables intact.
- Rollback restores the previous version.
- Derived tables show the new names and domains.
- Regression: stale local ancestor edges are pruned.
- Regression: a refresh cannot run while the lock is held.
- The schema inspector flags a missing primary key.
- The preflight blocks a CDM version mismatch.

**Pipeline.**
- Chunk boundaries never duplicate or lose a line, for any chunk size.
- Regression (DP-970): a quote inside a name loads intact.
- Malformed rows are counted.
- If a chunk is killed mid-load, it rolls back and the retry produces correct counts.
- Append upserts, deduplicates synonyms and never deletes.
- The mixed-release warning fires.
- CPT4 and metadata files are recorded as skipped.
- `complete-upload` rejects a size mismatch.
- Cancel drops the version database.
- Non-admins get 403 on every endpoint.
- The command never touches the live database.

**Review.**
- Each change type is detected, including a domain move and an invalidation with its replacement.
- Impact severities are mapped correctly.
- Activation requires `confirm_impact` when the guard applies.
- Regression: an unknown distribution concept appears in `distribution_unknown_concepts`.

**Browse.**
- Search works by id, by code and by name prefix.
- The `in_data` flag is correct.
- `?version=` reads the requested version.
- The per-collection count of unknown concepts is correct.

**End to end in dev,** using the Feb-2026 export:
- Import via the CLI and via the portal.
- Record per-table timings, the load method used and the database size in the runbook.
- Activate, and confirm that the Term Directory and the NLP update without a gap.
- Roll back, and confirm that the previous release is served again.
