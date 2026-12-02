# Request audits

Two global middleware, appended in `bootstrap/app.php`, record every request:

- `App\Http\Middleware\LogHttpRequests` writes an `Incoming Request` line to the application log before the request is handled.
- `App\Http\Middleware\AuditRequests` writes a `request_audits` row after it is handled. The row holds the user id, method, URI, status, IP address, user agent and the payload, minus `password` and `token`.

## Excluding paths

Each middleware has a static `except()` list of path patterns, matched with `$request->is()`, and set in `bootstrap/app.php`:

| Pattern | `LogHttpRequests` | `AuditRequests` |
|---|---|---|
| `auth/callback*` | logged | skipped |
| `api/v1/task/nextjob/*` | skipped | skipped |

`api/v1/task/nextjob/*` is skipped because every BUNNY polls it every few seconds. With around 100 BUNNYs that's over a million rows a day, and they hold nothing new: `CollectionPollRecorder` records each poll, and handed-out tasks are in `tasks` and `task_runs`. Rejected polls still show up, because `CollectionHostBasicAuth` logs each rejection at error level.

The lists are paths rather than route names because both middleware are global, which means they run before a route is matched. Laravel's `withoutMiddleware()` only affects route and group middleware, so it can't be used here. The middleware stay global rather than moving into the `api` and `web` groups, because group middleware never runs for 404s, `/up`, Horizon, the Swagger docs, storage or Passport's `oauth/token`. This is the same pattern as Laravel's `PreventRequestsDuringMaintenance::except()`.

If the nextjob route's path changes, update the lists too. `tests/Feature/RequestAuditExclusionTest.php` fails if they no longer match.

## Purging existing nextjob rows

The deployment step `2026_12_02_000001_purge_nextjob_request_audits` dispatches `PurgeNextJobRequestAudits` with the table's lowest and highest ids at deploy time. The job:

- deletes nextjob rows in primary-key ranges of 10,000, so no statement is long-running and `uri` needs no index;
- re-dispatches itself after 50 ranges;
- stops at the highest id it was given.

How to operate it: `docs/RUNBOOKS/dp-1309-request-audit-purge.md`.

## Retention

The `request-audit-prune` ApiCommand dispatches `PruneRequestAudits`. The job deletes rows older than `system.request_audit_retention_months` (`CDS_REQUEST_AUDIT_RETENTION_MONTHS`, default 3). It does nothing unless the global-only flag `request-audit-retention` is on (it's off by default) and the retention is at least 1 month.

The job finds the lowest id created at or after the cutoff once. It then deletes every row below that id, in batches of 10,000, for up to 50 batches per run. Each re-dispatch carries that id forward.

It deletes by id rather than by `created_at` because `created_at` has no index. A locking `DELETE ... WHERE created_at < ?` would scan the whole table on its last, empty batch. That would lock the gap at the end of the table, blocking the insert in `AuditRequests` on every request until the scan finished. This relies on ids rising with `created_at`, which holds for an insert-only table.

The prune runs only when Cloud Scheduler calls it. That needs an entry in `<env>/locals.tf` and a resource in `<env>/12-cloudscheduler.tf` in `cohort-discovery-infrastructure` for each environment. In each environment, turn the flag on only after the nextjob purge has finished there.
