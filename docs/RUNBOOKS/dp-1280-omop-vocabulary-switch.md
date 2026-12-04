# Switching an environment to versioned OMOP vocabularies (DP-1280)

How to move dev, preprod or prod from the hand-loaded vocabulary to versioned vocabularies, and then load a new Athena release from the `db-migration` VM. How the feature works is in [`docs/ARCHITECTURE/omop-vocabulary-versioning.md`](../ARCHITECTURE/omop-vocabulary-versioning.md). The general operator guide is [`docs/OPERATIONS/omop-vocabulary-import.md`](../OPERATIONS/omop-vocabulary-import.md).

The switch has two parts:

1. **Deploy the API.** This registers the vocabulary already in `DB_OMOP_DATABASE` (`omop-full-vocabulary` in every environment) as version 1, the baseline. Users see no difference.
2. **Load and activate a new release** from the `db-migration` VM, using the commands below. This is the first moment users see a change.

## 1. What the deploy does

| Step | Effect | User-visible? |
|---|---|---|
| `migrate --force` | Creates the empty tables `omop_vocabulary_versions`, `omop_vocabulary_import_chunks`, `omop_vocabulary_concept_changes`, `omop_vocabulary_concept_impacts` and `distribution_unknown_concepts` in the app database. Never touches the vocabulary database. | No |
| `deploy:run`: `register_baseline_vocabulary_version` | Queues `RegisterBaselineVocabularyVersion`. It records the live vocabulary as version 1, `Baseline`, `active`, with database name `omop-full-vocabulary`. It reads the Athena release from the `vocabulary` table, **estimated** row counts (from `information_schema`, so they can be stale or 0) and any schema differences (stored as a `schema_mismatch` warning). It creates and drops a throwaway `omop_schema_reference_*` database to compare schemas. | No |
| Feature flag `admin-omop-vocabulary` | Off by default. While it's off, every `/v1/admin/omop/*` endpoint returns 400 and the web hides the Vocabulary tab. The CLI commands work whatever the flag says. | No |

Check the baseline after the deploy. On the VM (section 2) run:

```bash
php artisan app:omop-vocabulary-list
```

Expect `1 | Baseline | active | baseline | <release> | 5.4 | omop-full-vocabulary`. If the queue job hasn't run, the first activation registers the baseline itself.

## 2. Prepare the `db-migration` VM

The VM was made by hand and isn't in Terraform. It's in `europe-west1-c` in dev and `europe-west1-b` in preprod and prod.

> **The VM is stopped every day at 18:00 Europe/London** by the Cloud Scheduler job `stop-db-migration-vm`. A running import or activation is killed with it. Start early in the day, or pause that scheduler job until you've finished. If it happens anyway, see section 6.

1. Start the VM and open a `tmux` session. Every long command below runs inside it.
2. Put the API code at **the same release as the deployed API**:
   ```bash
   cd /path/to/project-daphne-api
   git fetch --tags && git checkout <deployed tag>
   composer install --no-dev
   ```
3. Give it an `.env` that matches the API service for that environment. These must match the Cloud Run service:
   - `DB_*` and `DB_OMOP_*`, with `DB_OMOP_DATABASE=omop-full-vocabulary`.
   - `REDIS_*`, with `CACHE_STORE=redis`. The vocabulary lock is a cache lock, and it must be shared with the API so its view refreshes wait for an activation.
   - `FILESYSTEM_DISK=gcs` and the bucket settings. The import uploads the files there before loading them.
4. Pre-flight checks:
   ```bash
   php artisan app:omop-vocabulary-list
   php artisan tinker --execute='echo json_encode(DB::select("SHOW GRANTS")), PHP_EOL; echo json_encode(DB::select("SHOW VARIABLES LIKE \"local_infile\"")), PHP_EOL;'
   ```
   - The list command proves the VM can reach the database.
   - The grants must allow `CREATE`, `DROP` and `ALTER` on `omop_%` and on `omop-full-vocabulary`. The activation creates databases and moves tables between them.
   - `local_infile` decides the load method. `ON` uses fast bulk loading. `OFF` falls back to batched inserts, which works but is slower.
5. Check the Cloud SQL disk has room. A lean release (below) needs about **12 GB** for the new version database. A full release with `CONCEPT_RELATIONSHIP` needs more. Binary logging is on, so the load also writes roughly the same again as binary logs, which are kept for 7 days.

## 3. Get the files

1. Download the release from Athena onto the VM and unzip it. **Don't run `cpt4.jar`**, and don't edit or "clean" any file.
2. Decide what to load. A fresh import needs `CONCEPT.csv` and `CONCEPT_ANCESTOR.csv`. The rest are optional. To leave large optional files out without editing anything, load a folder of symlinks. The local run on 2026-12-04 used this lean set:
   ```bash
   A=/path/to/unzipped/athena
   mkdir -p ~/athena-lean
   for f in CONCEPT CONCEPT_ANCESTOR CONCEPT_SYNONYM VOCABULARY DOMAIN CONCEPT_CLASS RELATIONSHIP; do
     ln -sf "$A/$f.csv" ~/athena-lean/
   done
   ```
   It leaves out `CONCEPT_RELATIONSHIP` (2.1 GB), which only supplies replacements for deprecated concepts in the review, and `DRUG_STRENGTH`. Include `VOCABULARY.csv`, or the review reports every live vocabulary as dropped.

## 4. Import

```bash
php artisan app:import-omop-vocabs ~/athena-lean --mode=fresh --label="Athena v5.0 27-FEB-26" --sync
```

- `--sync` runs every phase in this process, so it doesn't depend on the API's Horizon.
- It prints `Created vocabulary version N` straight away. It finishes with `Version N is ready.`
- **It never touches the live vocabulary.**

To follow it, open a second `tmux` pane and run:

```bash
php artisan app:omop-vocabulary-watch N
```

The watch command shows:
- per-file load progress
- each table's index rebuild and how long it took
- review rows as they are written
- the MySQL statement running during finalise, delta and impact

Measured locally on 2026-12-04 (MySQL 8.4 with a 2 GB buffer pool and 2 CPUs; lean set, 2.9 GB of files):

| Phase | Took |
|---|---|
| Upload and load (7.1M concepts, 78.8M ancestors, 2.8M synonyms) | 13 min |
| Index (`concept` 76 s, `concept_ancestor` 4 min) | 5½ min |
| Finalise, delta and impact | under 1 min, against a 3.9k-concept live vocabulary |

Cloud SQL will differ. Against a full live vocabulary, delta compares 7M concepts on each side, so allow longer.

## 5. Review, then activate

```bash
php artisan app:omop-vocabulary-list
php artisan app:omop-vocabulary-check-schema N
php artisan tinker --execute='$v = App\Models\OmopVocabularyVersion::find(N); dump($v->athena_release, $v->delta_summary, $v->impact_summary, $v->warnings);'
```

- `check-schema` must report that the version matches the expected schema.
- `delta_summary` shows the concepts added, removed and changed.
- `impact_summary.requires_impact_confirmation` says whether activation needs `--confirm-impact`. It does when a concept in the custodians' data would disappear, a vocabulary used in the data is dropped, or `concept` or `concept_ancestor` is empty.
- Read every warning. A "vocabulary missing from this export" warning almost always means the Athena export left it out.

Then activate:

```bash
php artisan app:omop-vocabulary-activate N --sync              # add --confirm-impact when required
php artisan app:omop-vocabulary-list
```

What happens:
1. A single `RENAME TABLE` swaps the version's tables into `omop-full-vocabulary`. The baseline's tables move into `omop_cdm54_v1`. The swap is instant, and nobody sees a partial vocabulary.
   - The swap waits at most 10 seconds for queries already running on the live vocabulary, for example an NLP reload.
   - If they don't finish in time, it fails with "Nothing was swapped; try again", the version goes back to `ready`, and you can run the command again.
   - While it waits, new reads of the vocabulary queue behind it, so API and NLP lookups can pause for up to 10 seconds.
2. The command then rebuilds the Term Directory views and the local `concept_ancestors` table. Queued distribution refreshes from the API hold back only during the swap itself. If the vocabulary is locked, they go back on the queue for a minute.
3. The NLP service picks up the new vocabulary within about 5 minutes. Until then it answers from its previous copy.

Check afterwards:
- `-list` shows N `active` and 1 `archived`.
- `php artisan app:omop-vocabulary-check-schema` checks the live database.
- The Term Directory still loads and its counts look right.

## 6. When something goes wrong

**The import was killed** (the 18:00 VM stop, a lost SSH session, or MySQL restarted). The version stays `importing` with a chunk stuck `running`. Rows already loaded are committed and are kept. Resume from where it stopped:

```bash
ps aux | grep import-omop-vocabs                 # make sure the original process has gone
php artisan app:omop-vocabulary-resume N
```

- It asks you to confirm the original process has stopped, then carries on in this process from the phase that was interrupted.
- If the process stopped while still uploading files (`-list` shows `uploading`), you can't resume it. Cancel it in the admin portal and run the import again.
- Only unfinished chunks run again. Rebuilding indexes is safe to repeat.

**The import failed** (`-list` shows `failed`). Read the error with `app:omop-vocabulary-watch N`, fix the cause, then run `php artisan app:omop-vocabulary-resume N`.

**Activation was interrupted**, or went wrong. Run `-list`.
- **N is `active`.** The swap completed, but the rebuilds after it may not have run. Run them again:
  ```bash
  php artisan tinker --execute='App\Jobs\RefreshLatestDistributionsView::dispatchSync(); App\Jobs\RefreshDistributionConceptsView::dispatchSync(); App\Jobs\PopulateLocalConceptAncestors::dispatchSync();'
  ```
- **N is still `activating`.** The process died mid-swap. Stop and investigate before doing anything else. Activation isn't crash-safe yet (DP-1280 follow-up A13.1).

**Roll back** to the previous vocabulary:

```bash
php artisan app:omop-vocabulary-activate 1 --sync
```

It's the same atomic swap in reverse. Rolling back to the baseline skips the schema check.

## 7. Clean up

- Each archived version keeps its own database (`omop_cdm54_v{id}`). Once you're happy with the new vocabulary, keep the baseline for a while as a rollback, then delete old versions from the admin portal. Deleting drops the database and can't be undone.
- Uploaded files stay in the bucket under `vocabulary-imports/`. Delete them when you no longer need to re-run the import.
- Delete the Athena download and the symlink folder from the VM.
