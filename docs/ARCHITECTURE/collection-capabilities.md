# Collection capabilities

Some behaviour depends on the collection a query runs against, not on who is asking. For example, the query builder limits rules to what BUNNY v1 can run, which only matters for collections whose BUNNY is v1. Model these as **collection capabilities**, not as feature flags.

This is a design for when one is needed. Only `location_enabled`, `death_enabled` and `specimen_enabled` exist today.

## The model

**Effective behaviour = feature flag AND collection capability.**

- The **feature flag** is an admin's decision about who gets a feature: rolling it out, or switching it off. It can be overridden per user or workgroup (see `scoped-feature-flags.md`).
- The **collection capability** is a fact about what one collection can do.

Location already works this way. `QuerySubmissionService::handle` fails a location query's task on a collection unless the user has `query-builder-use-location` **and** the collection has `location_enabled`. The query's other collections still run.

Specimen is a capability with no feature flag. Specimen concepts were already selectable in the query builder before `specimen_enabled` existed, so a flag would only hide something users already had. A specimen query's task fails on any collection without `specimen_enabled`, with the reason "Specimen data not yet available". Without this, a BUNNY older than 1.7.0 rejects the query, never reports back, and the task fails after three attempts with no reason shown. A newer BUNNY with `OMOP_SPECIMEN_ENABLED` off runs the query without the specimen table, so the count is silently too low.

`specimen_enabled` defaults to off, like Location and Death. The deployment step `2026_12_15_000001_enable_specimen_for_bunny_1_7_collections` turned it on once for every collection whose latest `bclink` was 1.7.0 or newer, so collections that already answered Specimen kept working. After that it is only changed by hand. It is not re-derived on later metadata, because upgrading BUNNY does not turn on `OMOP_SPECIMEN_ENABLED`, and re-deriving would undo manual changes.

The BUNNY version still limits which flags can be on. Specimen needs BUNNY 1.7.0, Location 1.8.0 and Death 1.9.0 (`MissingDataTable::minimumBunnyVersion`):

- `CollectionMetadataObserver` turns a flag off when new metadata reports an older version, and logs a warning. It never turns a flag on, because a new enough BUNNY can still have that table switched off.
- Updating a collection refuses to turn a flag on (from off) for an older version, with a 422 explaining which version is needed (`SupportedByBunnyVersion`). A flag that is already on is let through, because the edit form sends every flag on each save and would otherwise block unrelated edits until the observer turns the flag off.
- A missing or unreadable `bclink` leaves the flags alone in both cases.

## Why not a feature flag scoped to collections

Pennant could store `Feature::for($collection)` rows, and `FeatureResolver` could read them. It isn't used for this because:

- **A query has no single answer.** A query targets several collections at once, so a per-collection flag has no one value. The way to combine them depends on the behaviour:
  - BUNNY v1 constraints apply if **any** selected collection is v1;
  - location runs where it's supported and fails elsewhere.

  A generic resolver can't know which rule applies.
- **Automatic values would clash with admin choices.** A value derived from metadata would be rewritten on every ingestion. That would overwrite an admin's choice, or an admin's row would block a real change. Nothing would record where a value came from.
- **Flags are read in the wrong place.** Flags resolve for the signed-in user, through `GET /api/v1/features` and the web app's `useFeatures`. Capabilities are needed per collection: in the query builder's collection panel and at submission.

## Storing a capability

- **One capability:** use a boolean or string column on `collections`, as `location_enabled`, `death_enabled` and `specimen_enabled` are.
- **Several capabilities, some set automatically:** use a `collection_capabilities` table with these columns:

| Column | Holds |
|---|---|
| `collection_id` | The collection |
| `capability` | The capability's name |
| `value` | Its value |
| `source` | `metadata` or `admin` |
| `updated_at` | When it last changed |

How the sources work together:
- An `admin` row wins over a `metadata` row, so an admin can correct a wrong value.
- Ingestion only writes `metadata` rows, so it never overwrites an admin's correction.
- If a capability is unknown, assume the most restricted behaviour.

## Blocked tasks and collection health

A task failed at submission (missing table, or the backlog limit) goes through `TaskFailureRecorder`, which gives it a `Result` and a `TaskRun` with `worker_id = 'system'` (`TaskRun::SYSTEM_WORKER_ID`). No BUNNY ever sees it. The admin collection list's `last_successful_query` and `last_query` leave out A-type tasks with a system run, so they describe what the BUNNY actually did:

- `last_successful_query`: the newest task a BUNNY answered.
- `last_query`: the newest finished task, whether it succeeded or failed. The web app's Cohort health check warns when this one failed.

The task history reports tasks with a system run as `blocked` instead of `failed`.

`attempts = 0` is not enough to spot a blocked task. `TaskCleanupJob` times out tasks no BUNNY claimed (for example while it is offline), and those keep `attempts = 0` too. They are real failures, so they count as `failed` and can be the `last_query`.

## Setting capabilities automatically

A capability can only be derived from what BUNNY sends:

- **The metadata file.** `App\Jobs\ProcessMetadataFile` reads `biobank, protocol, os, bclink, datamodel, rounding, threshold` into `collection_metadata`. `bclink` is BUNNY's own package version (dev builds look like `1.9.9.dev1+g31b6d5aee`), so a capability that only depends on the version can be derived from it after `CollectionMetadata::create`, as `CollectionMetadataObserver` does. A new column, such as the optional tables BUNNY has enabled, would need BUNNY to send it. It updates only when a distribution job runs.
- **Polling.** `TaskController@nextJob` runs `CollectionPollRecorder::record` on every poll, so a version header could be recorded there. It would stay current after a BUNNY upgrade. BUNNY sends no version or worker id today; the code falls back to the request IP.

Anything beyond the version needs a change on the BUNNY side first.

## Using a capability

- **Submission:** add a reason to the location and death checks in `QuerySubmissionService::handle`. Use `taskFailureRecorder->failWithReasons`, so only the collections that can't run the query fail and the user sees why.
- **Query builder:** use the collections selected in `CollectionsRightPanel` to apply constraints and show hints, as is done for location and death.

## Worked example: `constrain-for-bunny-v1`

Today this is a global-only flag, and only the web app reads it. When it is on, the query builder allows an age constraint **or** a time constraint on a rule, not both, and makes timeframes one-directional. The API doesn't check it.

As a capability it would work like this:
1. BUNNY reports its version, through the metadata file or a polling header.
2. A collection capability records whether that version can run combined age and time constraints. An unknown version counts as v1.
3. The query builder applies the v1 constraints when the flag is on **or** any selected collection can't run combined constraints.
4. Submission fails the task on any collection that can't run the query.
5. Once every BUNNY reports its version, the flag is redundant. Remove it from `config/features.php`, and `FeatureSeeder` purges it.

Open questions:
- Exactly what can BUNNY v2+ run that v1 can't?
- Will BUNNY send a version, and by which route?

Until a capability exists, a flag that really describes what a collection can do should be marked `'overridable' => false` in `config/features.php`. Otherwise a user or workgroup override could allow queries that the collection can't run.
