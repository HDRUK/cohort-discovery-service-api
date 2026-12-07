# Loading a new OMOP vocabulary from the `db-migration` VM (DP-1280)

A step-by-step checklist for loading an Athena release into an environment and making it live. Run every command on the `db-migration` VM, in order. Each step says what you should see. If you see something else, go to the matching **Troubleshooting** entry at the end and don't carry on until it's sorted.

How the feature works is in [`docs/ARCHITECTURE/omop-vocabulary-versioning.md`](../ARCHITECTURE/omop-vocabulary-versioning.md).

**Safe to stop at any point before step 9.** Steps 1–8 never touch the live vocabulary. Users only see a change at step 9, and step 10 undoes it.

---

## 0. Before you start

- [ ] Pick the environment: dev, then preprod, then prod. Do each one end to end before moving on.
- [ ] Tell the team in the usual channel: the environment, and that the Term Directory and NLP search will switch vocabulary at step 9.
- [ ] Allow most of a working day. Measured locally on the lean file set (2.9 GB): load 13 min, index 5½ min, finalise under 1 min. Cloud SQL will be slower.
- [ ] **The VM is stopped every day at 18:00 Europe/London** (Cloud Scheduler job `stop-db-migration-vm`). Start in the morning, or pause that job until you've finished. If the VM stops mid-import, step 7 resumes it. If it stops mid-activation, step 9 recovers it.
- [ ] The API release containing DP-1280 is already deployed to this environment. Its deploy creates the two empty tables `omop_vocabulary_versions` and `omop_vocabulary_import_chunks` in the app database, and its deployment step seeds the version statuses (`uploading` … `archived`) into the `states` table. It doesn't touch the vocabulary database.

## 1. Start the VM and open `tmux`

The VM isn't in Terraform. It's in `europe-west1-c` in dev, and `europe-west1-b` in preprod and prod.

```bash
tmux new -s vocab        # later: tmux attach -t vocab
```

Every long command below runs inside `tmux`, so a dropped SSH session doesn't kill it.

## 2. Put the API code on the VM at the deployed release

```bash
cd /path/to/project-daphne-api
git fetch --tags
git checkout <the tag deployed to this environment>
composer install --no-dev
```

**Don't run `php artisan migrate` on the VM.** The API deploy runs the app migrations. Never run `database/migrations_omop` against the live vocabulary. The import builds its own databases.

## 3. Check the VM's `.env`

It must match the Cloud Run API service for this environment. Check these values:

| Setting | Must be |
|---|---|
| `DB_*` and `DB_OMOP_*` | Same as the API. `DB_OMOP_DATABASE` is the live vocabulary database (`omop-full-vocabulary`). |
| `DB_OMOP_HOST` | Same server as `DB_HOST`. Activation moves tables between databases on one server. |
| `CACHE_STORE` | Same as the API, so the VM and the API share the rebuild lock. |
| `OMOP_VOCABULARY_IMPORT_DISK` | `local`. Only used when you import from a folder on the VM (step 5, option A): the import copies the files into `storage/app/private/vocabulary-imports/` and reads them from there. |
| `GOOGLE_CLOUD_STORAGE_BUCKET` and credentials | Only for importing from a bucket (step 5, option B). The `gcs` disk must point at the bucket holding the Athena files, and the VM's service account (or `GOOGLE_APPLICATION_CREDENTIALS`) must be able to read it. |

Then check that the two connections point at the same server:

```bash
php artisan db:show
php artisan db:show --database=omop
```

**Expect:** the same `Host` and `Port` in both. The second shows `Database  omop-full-vocabulary`. → If not: **T3**.

## 4. Check database rights, load method and disk space

Open a MySQL prompt on the vocabulary connection:

```bash
php artisan db omop
```

At the `mysql>` prompt:

```sql
SHOW GRANTS;
SHOW VARIABLES LIKE 'local_infile';
exit
```

**Expect:**
- The grants allow `CREATE`, `DROP`, `ALTER`, `INSERT`, `SELECT` on `omop_%` and on `omop-full-vocabulary`. → If not: **T4**.
- `local_infile` is `ON`. `OFF` still works, but loads with batched inserts and is several times slower.

Check disk space:

```bash
df -h .
```

- **The VM** needs free space at least the size of the files you'll load (about 3 GB for the lean set) for option A in step 5. Option B only needs room for one chunk at a time.
- **Cloud SQL** needs about 12 GB free for a lean release, plus roughly the same again for binary logs, which are kept for 7 days. A full release with `CONCEPT_RELATIONSHIP` needs more. Check in the Cloud SQL console.

## 5. Get the Athena files

Unzip the Athena download and put the files in **one** of two places:

- **Option A, a folder on the VM.** The import copies them into `storage/app/private/vocabulary-imports/` first, so the VM needs room for two copies.
- **Option B, a folder in the GCS bucket** of the `gcs` disk. Nothing is downloaded or copied: the import reads the files from the bucket in ranges.

Either way:
- **Don't run `cpt4.jar`.**
- Don't edit or "clean" any file. They load exactly as Athena ships them.
- **Don't change the files once the import has started.** Each file's size is recorded at the start, and a file whose size changes is refused.

Then choose the file set.
   - **Required:** `CONCEPT.csv` and `CONCEPT_ANCESTOR.csv`.
   - **Always include `VOCABULARY.csv`.** The release label is read from it.
   - The lean set leaves out `CONCEPT_RELATIONSHIP` (2.1 GB) and `DRUG_STRENGTH`. **After activation, those two live tables are empty.** Nothing in Daphne reads them today.

**Option A: lean set on the VM.** Make a folder of symlinks, so nothing is edited:

```bash
A=~/athena-<release>
mkdir -p ~/athena-lean
for f in CONCEPT CONCEPT_ANCESTOR CONCEPT_SYNONYM VOCABULARY DOMAIN CONCEPT_CLASS RELATIONSHIP; do
  ln -sf "$A/$f.csv" ~/athena-lean/
done
```

**Option B: lean set in the bucket.** Upload just those files to a folder of their own. The import loads every Athena file it finds in the folder:

```bash
A=~/athena-<release>
for f in CONCEPT CONCEPT_ANCESTOR CONCEPT_SYNONYM VOCABULARY DOMAIN CONCEPT_CLASS RELATIONSHIP; do
  gsutil cp "$A/$f.csv" gs://<bucket>/athena/<release>-lean/
done
gsutil ls -l gs://<bucket>/athena/<release>-lean/
```

**Expect:** the seven files, with the same sizes as on your machine.

## 6. Import

Option A, from the VM folder:

```bash
php artisan app:import-omop-vocabs ~/athena-lean --label="Athena <release>"
```

Option B, from the bucket. The path is the folder inside the bucket, without `gs://<bucket>/`:

```bash
php artisan app:import-omop-vocabs athena/<release>-lean --disk=gcs --label="Athena <release>"
```

**Expect,** straight away (option B prints no `copying` lines):

```
Live vocabulary is version 1 (Baseline, release v5.0 …).
Created vocabulary version 2 (Athena <release>).
   Follow it from another session with: php artisan app:omop-vocabulary-list 2 --watch
   - copying CONCEPT.csv (…) to storage
   …
```

- **The first import registers the vocabulary that's already live as version 1, "Baseline".** That is what step 10 rolls back to.
- The new version is **N** (2 the first time).
- **It never touches the live vocabulary.**

To follow progress, open a second `tmux` window (`Ctrl-b c`) and run:

```bash
php artisan app:omop-vocabulary-list N --watch
```

It redraws every 5 seconds: per-file chunk progress, each index rebuild, and any error. It stops when the import finishes.

**Expect** the import command to end with:

```
Version N is ready.
   Check it with: php artisan app:omop-vocabulary-list N
   Then make it live with: php artisan app:omop-vocabulary-activate N
```

→ If it ends with `Version N is failed: …`: **T6**.

## 7. Only if the import stopped: resume it

Use this if the VM stopped, SSH dropped outside `tmux`, or the import failed and you fixed the cause. It also works when `list` shows the version stuck in `uploading`, because the VM stopped while the files were being copied (option A).

```bash
ps aux | grep import-omop-vocabs        # the original process must have gone
php artisan app:omop-vocabulary-resume N
```

- Answer `yes` when it asks whether the original process has stopped.
- Rows already loaded are kept. Only unfinished chunks run again.
- **Expect:** `Version N is ready.`
- If it says a file `in storage is … bytes but the source was … bytes`, the copy was cut short. Start a new import (step 6).

## 8. Check the version before making it live

```bash
php artisan app:omop-vocabulary-list N
```

**Expect all of these:**
- The header shows `ready` and the release you downloaded.
- Every file shows all chunks done (e.g. `12/12`) and `Failed 0`.
- The row counts are plausible. For a full Athena release, `concept` is in the millions and `concept_ancestor` in the tens of millions.
- **`Schema: matches database/migrations_omop.`** → If it lists differences: **T8**.
- Warnings:
  - `cpt4_skipped` is expected.
  - A handful of `malformed rows` is normal. Thousands means a damaged file: re-download it.
  - `incomplete_tables` means `concept` or `concept_ancestor` is empty or missing. Activation will refuse this version. Re-import.

Compare it with what's live now:

```bash
php artisan app:omop-vocabulary-list
```

**Expect:** version 1 `Baseline` `active`, and version N `ready`.

## 9. Make it live

```bash
php artisan app:omop-vocabulary-activate N
```

**Expect:** `Version N is now live.`

What happens:
1. **The swap.** One atomic `RENAME TABLE` moves N's tables into `omop-full-vocabulary` and the baseline's tables into `omop_cdm54_v1`. Nobody sees a half-swapped vocabulary.
   - It waits at most 10 seconds for queries already running on the vocabulary.
   - If they don't finish in time, it says `Nothing was swapped; try again`. Run the same command again.
2. **The rebuilds.** The Term Directory views and the local concept-ancestor table are rebuilt in this process. This can take a few minutes.
3. **NLP search** picks up the new vocabulary within about 5 minutes.

Then check:
- `php artisan app:omop-vocabulary-list` shows N `active` and 1 `archived`.
- `php artisan app:omop-vocabulary-list N` still shows `Schema: matches database/migrations_omop.`
- In the web app, the Term Directory loads and its counts look right.
- An NLP search for a common term (e.g. "diabetes") returns results after 5 minutes.

→ If the command was interrupted, or `list` shows a version `activating`: **T9**.
→ If it says `Version N is live, but refreshing the distribution views failed`: **T10**.

## 10. Roll back (only if something is wrong)

```bash
php artisan app:omop-vocabulary-activate 1
```

**Expect:** `Version 1 is now live.` It's the same atomic swap in reverse. Version N becomes `archived` and keeps its database, so you can activate it again later.

## 11. Clean up

- Delete the downloaded files and the copies the import made:

  ```bash
  rm -rf ~/athena-<release> ~/athena-lean
  rm -rf storage/app/private/vocabulary-imports/*
  ```

  For option B, delete the bucket folder once you're happy: `gsutil -m rm -r gs://<bucket>/athena/<release>-lean/`.

  `resume` can't be used after this.
- **Keep the baseline's database (`omop_cdm54_v1`)** until you're confident in the new vocabulary. It's your rollback. Deleting old versions comes with the admin API in a later release.
- If you paused the `stop-db-migration-vm` scheduler job, resume it.
- Tell the team you've finished.

---

## Troubleshooting

**T3. The two connections are on different hosts, or `Database` isn't `omop-full-vocabulary`.**
Fix `DB_OMOP_*` in the VM's `.env` to match the API service, then repeat step 3.

**T4. A grant is missing.**
Ask for the DB user to be granted `CREATE`, `DROP`, `ALTER`, `INSERT`, `SELECT` on `` `omop\_%`.* `` and on `` `omop-full-vocabulary`.* ``. Don't carry on without them. The import fails at its first step, and activation fails at the swap.

**T6. The import failed.**
1. Read the error with `php artisan app:omop-vocabulary-list N`.
2. Act on it:
   - **`… has every line wrapped in quotes` or `… has the wrong columns`:** re-download that file from Athena. Then start a new import (step 6). Don't resume.
   - **`… is missing from storage`:** the copied files (or the bucket folder) were deleted. Start a new import.
   - **`… in storage is … bytes but the source was … bytes`:** a copy was cut short, or a bucket file changed. Start a new import.
   - **`Loading … raised N warning(s), so nothing from this chunk was kept: …`:** MySQL couldn't store a value as it is, for example a value too long for its column or text in a number column. Nothing wrong was kept. Send the error to the dev team before resuming: the file or the schema needs looking at.
   - **A chunk timed out, or a lock wait timeout:** resume (step 7). Only that chunk runs again.
   - **`Access denied` or `command denied`:** go to **T4**, then resume.

**T8. The schema differs.**
- The version was built from `database/migrations_omop` minutes earlier, so differences mean the VM's code isn't the deployed release. Repeat step 2, then start a new import.
- Activation refuses a version whose schema differs.

**T9. Activation was interrupted, or a version shows `activating`.**
Run the same activate command again:

```bash
php artisan app:omop-vocabulary-activate N
```

It prints `Version N was left activating by an interrupted run. Finishing or undoing that swap first.` Then:
- **If the swap had already happened,** it records N as live and the baseline as archived, then runs the rebuilds.
- **If the swap hadn't happened,** it puts N back to `ready` and activates it normally.

Either way, it ends with `Version N is now live.`

**T10. The version went live, but the refreshes failed.**
The swap happened, and users already see the new vocabulary. Only the Term Directory views or the local concept-ancestor table are stale. Fix the cause shown in the error (often a lock wait or a timeout), then re-run just the refreshes:

```bash
php artisan app:omop-vocabulary-activate N --refresh
```

**Expect:** `Refreshed the distribution views and concept ancestors for version N.`

**Anything else.** Stop and ask before trying anything by hand. In particular, don't `RENAME`, `DROP` or `TRUNCATE` anything in `omop-full-vocabulary` or the `omop_cdm54_v*` databases.
