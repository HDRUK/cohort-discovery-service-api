# DP-1309: purging nextjob rows from request_audits

The release with DP-1309 stops new nextjob polls being audited, and its deployment step queues `PurgeNextJobRequestAudits` to delete the existing ones. The rows are deleted, not exported. Background is in `docs/ARCHITECTURE/request-audits.md`.

## 1. Before deploying

Check how much is there:

```sql
SELECT COUNT(*) FROM request_audits;
SELECT COUNT(*) FROM request_audits WHERE uri LIKE '/api/v1/task/nextjob/%';
SELECT ROUND((data_length + index_length) / POW(1024, 3), 2) AS size_gb
FROM information_schema.tables
WHERE table_schema = DATABASE() AND table_name = 'request_audits';
```

The `LIKE` count scans the whole table. On a very large table, skip it or run it out of hours.

## 2. Deploy

`deploy:run` runs `2026_12_02_000001_purge_nextjob_request_audits` once. Its output names the id range it queued:

```
php artisan deploy:run --status
```

## 3. Watch the purge

In Horizon, `PurgeNextJobRequestAudits` runs repeatedly, each run covering 500,000 ids and queuing the next. The purge is finished when no more are queued.

To check progress, find the lowest nextjob id left. MySQL walks the primary key and stops at the first match, so the query stays cheap once the early ranges are purged:

```sql
SELECT MIN(id) FROM request_audits WHERE uri LIKE '/api/v1/task/nextjob/%';
```

If a run fails, `$tries` is 1, so it isn't retried. Dispatch it again from the id it stopped at, using the same upper id from the step output:

```
php artisan tinker --execute="App\Jobs\PurgeNextJobRequestAudits::dispatch(<from id>, <upper id>);"
```

## 4. Reclaim space

Deleting rows doesn't shrink the InnoDB table file. When the purge has finished, rebuild the table in a quiet window:

```sql
OPTIMIZE TABLE request_audits;
```

On InnoDB this is an online rebuild. It needs free disk space roughly the size of the remaining table. Cloud SQL never shrinks its provisioned disk on its own, so the space only becomes free inside the instance. Reducing the disk size needs a new instance.

## 5. Turn on retention (optional)

1. Apply the `request-audit-prune` Cloud Scheduler job in `cohort-discovery-infrastructure` for the environment.
2. Set `CDS_REQUEST_AUDIT_RETENTION_MONTHS` if 3 months isn't wanted.
3. Turn on the `request-audit-retention` feature flag.

Do step 3 only after the purge has finished.
