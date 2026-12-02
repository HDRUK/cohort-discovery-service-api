# Request audits

`App\Http\Middleware\AuditRequests` is global middleware (`bootstrap/app.php`). After each request it writes a `request_audits` row with the user id, method, URI, status, IP address, user agent and the request payload, minus `password` and `token`.

`App\Http\Middleware\LogHttpRequests`, also global, writes an `Incoming Request` line to the application log once the request has been handled.

## What isn't audited

| Request | Skipped by | How |
|---|---|---|
| `auth/callback*` | `AuditRequests` | Path pattern in `$ignorePatterns`, from before DP-1309. |
| `task.nextjob` | `AuditRequests` and `LogHttpRequests` | The route opts out in `routes/api.php`. See below. |

Every BUNNY polls `GET /api/v1/task/nextjob/{collectionPid}` every few seconds. With around 100 BUNNYs in production that's over a million rows a day, and they hold nothing new:

- `CollectionPollRecorder` already records each poll.
- Tasks handed out are recorded in `tasks` and `task_runs`.

`status` and `result` under `v1/task` are still audited.

### Opting a route out

A route opts out with `->withoutMiddleware([AuditRequests::class, LogHttpRequests::class])`, as `task.nextjob` does. Laravel only applies `withoutMiddleware()` to route and group middleware, so on its own it does nothing to these two global middleware. Instead, each one checks the matched route's `excludedMiddleware()` and skips itself when listed.

They stay global rather than moving into the `api` and `web` groups, because group middleware only runs on matched routes. Moving them would stop auditing 404s, `/up`, Horizon, the Swagger docs, storage and Passport's `POST oauth/token`.

`LogHttpRequests` logs after the request is handled, because global middleware runs before the route is matched and only then can it see the opt-out. As a result the `Incoming Request` line now comes after any lines the controller logs.

The controller's own `Looking for new job` log line in `TaskController@nextJob` is unchanged.

## Removing the backlog

The deployment step `2026_12_02_000001_purge_nextjob_request_audits` dispatches `PurgeNextJobRequestAudits` with the lowest and highest `request_audits` ids at deploy time, then returns. The job:

- walks the primary key in ranges of 10,000 ids, deleting the nextjob rows in each range, so no statement is long-running and the `uri` column needs no index;
- re-dispatches itself after 50 ranges, keeping every run well under the Horizon timeout;
- stops at the highest id it was given, so it never chases rows written after the deploy.

Operating it is covered in `docs/RUNBOOKS/dp-1309-request-audit-purge.md`.

## Retention

`PruneRequestAudits` deletes `request_audits` rows older than `system.request_audit_retention_months` (`CDS_REQUEST_AUDIT_RETENTION_MONTHS`, default 3). It finds the lowest id created at or after the cutoff, then deletes every row below that id in batches of 10,000, re-queuing itself after 50 batches.

It deletes by id rather than by `created_at` because `created_at` has no index. A locking `DELETE ... WHERE created_at < ?` scans the whole table on its last, empty batch. Under REPEATABLE READ that locks every row and the gap at the end of the table, so the insert in `AuditRequests` waits on every request until the scan finishes. A range on the primary key only locks rows up to the first kept row. This relies on ids rising with `created_at`, which holds because rows are only ever inserted.

It does nothing unless:

- the global-only feature flag `request-audit-retention` is on (off by default), and
- the retention is at least 1 month. A missing or malformed env value cast to 0 doesn't empty the table.

It runs when the `request-audit-prune` ApiCommand is called (`POST /api/v1/services/caller/request-audit-prune`). Like the other ApiCommands it needs a Cloud Scheduler job in `cohort-discovery-infrastructure`: an entry in `<env>/locals.tf` and a resource in `<env>/12-cloudscheduler.tf` for each environment.

The delete lives in the job rather than in a `Prunable` model, because `php artisan model:prune` would prune a `Prunable` model without checking the flag.

Turn the flag on in an environment only after the nextjob purge has finished there, so the first prune doesn't meet the whole backlog.
