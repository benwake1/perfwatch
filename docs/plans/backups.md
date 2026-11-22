# Backups: all tables, ready for Amazon S3

## What changed
- `Backup::TABLES` now also holds `lab_task_runs` and `uptime_checks`. `lab_debug` is skipped on purpose (30-day TTL); it is in `Backup::SKIPPED_TABLES`.
- The backup, `RunBackup` and `deploy/backup.sh` all use `Backup::TABLES`, so nothing else listed tables. The only fixed list was the restore loop in DEPLOY.md (see below), which also missed `errors`.
- New test `tests/Feature/BackupTablesTest.php` parses `docker/clickhouse/init.sql` and fails if a table is in neither list (or a listed table no longer exists).
- Amazon S3: the region is now required (and must look like `eu-west-2`); no endpoint is needed. A leftover endpoint (e.g. from R2) is ignored for AWS, and the form hides the endpoint field for Amazon S3. rclone is also told `env_auth=false` so it never picks up credentials from the container. `NO_CHECK_BUCKET=true` stays: it is right for a bucket-scoped key (no `CreateBucket`/`HeadBucket` calls), so the bucket must already exist.
- Test: `SettingsTest::test_amazon_s3_needs_a_region_but_no_endpoint`. Full suite: 180 tests, all passing.

## Set up the S3 bucket
1. Create a bucket (any region, e.g. `eu-west-2`), ACLs disabled (default).
2. Keep **Block all public access** on.
3. Turn on **Versioning**. The nightly copy is an `rclone sync`, so a deleted or pruned local backup is deleted remotely too; versioning keeps the old version. Add a lifecycle rule to expire noncurrent versions after e.g. 30 days.
4. Create an IAM user with an access key and this policy (replace `BUCKET` and `PREFIX`, the Settings "Folder in the bucket"; drop the prefix condition and path if you use the whole bucket):

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Effect": "Allow",
      "Action": "s3:ListBucket",
      "Resource": "arn:aws:s3:::BUCKET",
      "Condition": { "StringLike": { "s3:prefix": ["PREFIX", "PREFIX/*"] } }
    },
    {
      "Effect": "Allow",
      "Action": ["s3:GetObject", "s3:PutObject", "s3:DeleteObject"],
      "Resource": "arn:aws:s3:::BUCKET/PREFIX/*"
    }
  ]
}
```

## Fill in Settings → Backups
- Destination: S3-compatible storage. Provider: **Amazon S3**.
- Region: the bucket's region (required). Endpoint: not shown.
- Bucket, Folder in the bucket (the PREFIX above), Access key ID, Secret access key.
- **Save** writes, reads-back-by-deleting and removes a small test file first; an error (access denied, wrong region) shows on the form and nothing is saved. Then **Back up now** and check the bucket after a minute.

## DEPLOY.md restore loop (replacement)
Replace `for t in pageviews lab_runs crux; do ... done` with a loop over whatever files the backup holds:

```bash
for f in backups/<ts>/clickhouse-*.native.gz; do
  t=$(basename "$f" .native.gz); t=${t#clickhouse-}
  gunzip -c "$f" | $c exec -T clickhouse \
    clickhouse-client --user "$(env_get CLICKHOUSE_USER)" --password "$(env_get CLICKHOUSE_PASSWORD)" \
    --database perf --query "INSERT INTO $t FORMAT Native"
done
```

Older backups simply have fewer files. `lab_debug` is not restored (it is disposable).

## Suggested wording
- README/DEPLOY "S3-compatible storage": "Amazon S3 needs the bucket's region and no endpoint. Turn on bucket versioning: the copy mirrors the server's last 7 backups, so versioning is your safety net."
