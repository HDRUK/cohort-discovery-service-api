# Importing, activating and rolling back the OMOP vocabulary

How the pieces work is in [`docs/ARCHITECTURE/omop-vocabulary-versioning.md`](../ARCHITECTURE/omop-vocabulary-versioning.md). Status, plans and open questions for DP-1280 are in the feature tracker, `cohort-discovery-service-claude-helpers/feature/DP-1280/`, which also has the full guide to loading a vocabulary by hand.

## How it works

- **The live vocab is never edited in place.** Every import builds a new **vocabulary version** in its own database.
- **Nothing changes for users until an admin activates it.** Activation swaps the whole vocab in one atomic step, so there is no downtime.
- **The previous version is kept**, so rolling back is the same one-step swap in reverse.
- **Imports run as Horizon jobs** on the `vocabulary` queue, and progress shows in the admin portal however the import was started.

## 1. Get the files from Athena

1. Download the release from Athena and unzip it.
2. **Leave CPT4 alone.** Don't run `cpt4.jar`. CPT4 is skipped by design because it is a US-only, licensed procedure vocabulary.
3. Check the folder has `CONCEPT.csv` and `CONCEPT_ANCESTOR.csv`. A fresh import needs both (`VocabularyFileCatalogue::REQUIRED_TABLES`).
   - `CONCEPT_RELATIONSHIP.csv`, `CONCEPT_SYNONYM.csv`, `VOCABULARY.csv`, `DOMAIN.csv`, `CONCEPT_CLASS.csv`, `RELATIONSHIP.csv` and `DRUG_STRENGTH.csv` are loaded when present and are optional. A required table that is missing or empty (for example a header-only file in an append) gives the version an `incomplete_tables` warning, which makes activation need explicit confirmation.
   - Any other files are listed as skipped, including `CONCEPT_CPT4.csv`, the `*_METADATA` files, `PACK_CONTENT`, `cpt4.jar` and `readme.txt`.
4. **Don't edit or "clean" the files.** They are loaded exactly as Athena ships them.
   - Athena files are tab-separated, even though they are named `.csv`.
   - A file where every line is wrapped in quotes is rejected.

## 2. Choose fresh or append

| You have | Mode |
|---|---|
| A full new Athena release | **fresh**. The new version contains exactly these files. |
| An export with only extra vocabularies to add, which may repeat rows already loaded | **append** onto a base version. Rows with a key are updated or added, duplicate synonyms are skipped, and nothing is deleted. |

**Things to know about append:**
- **The base defaults to the newest built version.** If that version isn't live yet, the new version includes its changes too.
- **Mixed releases trigger a warning.** If the extra vocabularies come from a different Athena release than the base, prefer a fresh import of a full export that includes them. Append can't remove ancestor or relationship rows that the newer release dropped.
- **You can re-run without uploading again.** If you picked the wrong mode or base, cancel or delete the version and use **Re-run** to build a new version from the same uploaded files.

## 3. Start the import

### From the admin portal

1. Go to **Admin → Vocabulary → Import vocabulary**.
2. Pick the unpacked folder. The portal lists the recognised, skipped and missing files before anything is uploaded.
3. Enter a label (e.g. `Athena v20260227`) and the mode. Optionally set the chunk size under Advanced.
4. Upload. Each file goes straight to cloud storage with its own progress bar. **Cancel** stops the upload and deletes what was sent.

### From the command line (manual import)

On a machine with the API code and env, such as the Compute Engine VM used for manual imports:

```bash
php artisan app:import-omop-vocabs /path/to/unpacked --mode=fresh --label="Athena v20260227" --follow
```

| Option | Purpose |
|---|---|
| `--mode=append --base={version}` | Merge onto an existing version |
| `--chunk-size-mb=32` | Size of each loading job. Lower it if chunks time out or fail |
| `--user={id}` | Record which admin started the import (otherwise it shows as a CLI import) |
| `--follow` | Print progress until the version is ready |
| `--sync` | Run the whole pipeline in this process, without Horizon. Use it on the `db-migration` VM (see [`docs/RUNBOOKS/dp-1280-omop-vocabulary-switch.md`](../RUNBOOKS/dp-1280-omop-vocabulary-switch.md)) and for local development |

The command validates and uploads the files, creates a version marked as a manual CLI import, and queues the same Horizon pipeline the portal uses. **It never touches the live tables.**

## 4. Watch progress

The version page shows each phase: plan, copy (append only), load, index, finalise, delta, impact. The index phase rebuilds the indexes that were dropped to speed up the load; on a full release it can take a while with no byte progress. It also shows per-file progress bars, malformed-row counts and errors. On the CLI, run `app:omop-vocabulary-watch {version}` in a second terminal. It redraws per-file load progress, each table's index rebuild and how long it took, the review rows written so far and the MySQL statement running during finalise, delta and impact. `--follow` and `app:omop-vocabulary-list` give a one-line summary.

| Problem | What to do |
|---|---|
| Chunks fail with timeouts or memory errors | **Retry** with a smaller chunk size, e.g. 16MB. Only unfinished work is re-run. |
| A `--sync` import was killed, e.g. the VM stopped | Once the process has gone, run `app:omop-vocabulary-resume {version}`. It carries on in this process from the interrupted phase. |
| Header validation fails | Re-download from Athena. Don't hand-edit files. |
| Many malformed rows | Check the samples on the **Chunks** tab. A handful is normal; thousands usually means a corrupted file. |
| You need to stop it | **Cancel** on the version page. There is no CLI command for it yet. The version's database is dropped. The uploaded files are kept for 30 days so you can re-run. |

Loading uses fast bulk loading when the database allows it, and batched inserts otherwise. The version records which method was used.

## 5. Review before activating

When the version reaches **Ready**, check its tabs:

- **Overview:** releases per vocabulary, old → new. A **"vocabulary missing from this export"** warning almost always means it wasn't selected in Athena, so fix the export rather than activating.
- **Changes:** concepts added, removed, renamed, moved between domains (e.g. Measurement → Observation), made non-standard, or deprecated (with their replacements).
- **Impact on data:** the changes that touch concepts in live distributions or concept sets, with the collections affected.
  - **High:** a concept in your data would no longer be in the vocabulary.
  - **Medium:** a concept is deprecated or non-standard, or its domain changed. A domain change moves it to another Term Directory tab.
  - **Low:** a concept was renamed.

## 6. Activate

Activate with **Activate** on the version page, or with this command:

```bash
php artisan app:omop-vocabulary-activate {version}          # queued, picked up by Horizon
php artisan app:omop-vocabulary-activate {version} --sync   # runs in this process and reports the result
```

- **Confirmation.** If the impact report has high-severity items, or a vocabulary used in your data is missing, you must confirm explicitly. In the portal that is a checkbox; on the CLI it is `--confirm-impact`.
- **What activation does:**
  1. Swaps the vocab in one atomic step.
  2. Rebuilds the distribution views and the local ancestor table.
  3. Records who activated it and when.
- **What users see.** Users never see a partial vocab.
- **NLP timing.** NLP search picks up the new vocab within about 5 minutes. Until then it keeps answering from the previous vocab.
- **Unknown concepts.** After activation, the version page and the Vocabulary page show how many concepts in your data aren't in the vocabulary. The **Unknown concepts** list shows each one, with the custodian's description.

## 7. Roll back

Activate the previous (archived) version, either with **Rollback** on its page or with `app:omop-vocabulary-activate {older version}`. It is the same atomic swap.

## 8. Housekeeping

- The active version and 2 archived versions are kept. Each one may take 15–25GB of database storage.
- Delete versions you no longer need from their page. You must type the version's label to confirm. Deleting drops that version's database and uploaded files, and can't be undone.
- Deleting a version never affects versions that were appended onto it, because each version is a complete copy.
- `app:omop-vocabulary-check-schema` checks that the live vocab tables match the expected schema. Pass a version ID (`app:omop-vocabulary-check-schema 12`) to check that version's database instead. It also runs automatically before every activation, except when rolling back to the baseline.
- After the first deploy with this feature, the vocab that was already loaded appears as version 1, **Baseline**. If its tables differ from the expected schema, the differences are stored as a `schema_mismatch` warning on it. Activation also registers the baseline if the deploy step hasn't run yet.
