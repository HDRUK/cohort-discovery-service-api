# Request audits

Two middleware record requests. Both are prepended to the `api` and `web` middleware groups in `bootstrap/app.php`:

- `App\Http\Middleware\LogHttpRequests` writes an `Incoming Request` line to the application log before the request is handled.
- `App\Http\Middleware\AuditRequests` writes a `request_audits` row after it is handled. The row holds the user id, method, URI, status, IP address, user agent and the payload, minus `password` and `token`.

They're prepended, so they still see requests that the group's own middleware rejects, such as a failed route-model binding.

## Excluding a route

A route opts out in the routes file with `withoutMiddleware()`:

| Route | File | Opts out of |
|---|---|---|
| `GET api/v1/task/nextjob/{collectionPid}` | `routes/api.php` | both |
| `GET auth/callback`, `POST auth/callback/finalise` | `routes/web.php` | `AuditRequests` |

Nextjob is excluded because every BUNNY polls it every few seconds. With around 100 BUNNYs that's over a million rows a day, and they hold nothing new: `CollectionPollRecorder` records each poll, and handed-out tasks are in `tasks` and `task_runs`. Rejected polls still show up, because `CollectionHostBasicAuth` logs each rejection at error level.

`withoutMiddleware()` only removes route and group middleware, never global middleware, which is why the two live in the groups rather than being appended globally. `tests/Feature/RequestAuditExclusionTest.php` checks that nextjob writes neither a log line nor an audit row, and that other routes write both.

## What isn't recorded

Group middleware only runs once a route has matched, so these requests are neither logged nor audited:

- paths with no matching route (404) or no matching method (405);
- `/up`;
- Passport's `oauth/*` routes;
- the Swagger docs.

Horizon uses the `web` group, so its requests are recorded.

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
