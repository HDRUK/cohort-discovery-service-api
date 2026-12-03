# DP-1309: purging nextjob rows from request_audits

Background: `docs/ARCHITECTURE/request-audits.md`. The rows are deleted, not exported.

## 1. Before deploying

Size the table:

```sql
SELECT COUNT(*) FROM request_audits;
SELECT ROUND((data_length + index_length) / POW(1024, 3), 2) AS size_gb
FROM information_schema.tables
WHERE table_schema = DATABASE() AND table_name = 'request_audits';
```

Every deleted row is written to the binary log. On a large table, check the instance's free disk space and binary-log retention before deploying (`SHOW VARIABLES LIKE 'binlog_row_image'`, and point-in-time recovery settings in Cloud SQL). If the disk auto-grows, it never shrinks.

## 2. Deploy and watch

`deploy:run` dispatches `PurgeNextJobRequestAudits` once, and `php artisan deploy:run --status` shows the step as ran. In Horizon the job runs repeatedly, each run covering 500,000 ids. It's finished when no more are queued.

Each run retries up to 3 times. If a run still fails, dispatch it again from the id it reached:

```
php artisan tinker --execute="App\Jobs\PurgeNextJobRequestAudits::dispatch(<from id>, <upper id from the step output>);"
```

## 3. Afterwards

Deleting rows doesn't shrink the table file. Rebuild it in a quiet window:

```sql
OPTIMIZE TABLE request_audits;
```

This is an online rebuild, and it needs free disk space about the size of the remaining table.

Then, if you want retention, add the `request-audit-prune` Cloud Scheduler job, optionally set `CDS_REQUEST_AUDIT_RETENTION_MONTHS`, and turn on `request-audit-retention`.
