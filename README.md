# Yii2 Data Archive

**English** · [简体中文](README.zh-CN.md)

Archive append-only MySQL logs one calendar day at a time. Each archive is a gzip-compressed JSON Lines file with one source row per line.

By default, the task downloads the archive and checks its size and SHA-256 checksum. OSS users can opt into CRC64 verification and resume without downloading the object. Both modes compare each row with the source table before deletion. Each batch of deletions and its progress update commit in the same transaction, so an interrupted run can resume safely. **Commands preview by default.**

## Requirements

- Use PHP 7.4 or later, Yii 2.0.56 or later in the 2.x series, and MySQL InnoDB with PDO MySQL. Reserve SQLite for isolated, single-process tests.
- Set `'charset' => 'utf8mb4'` on the Yii `db` connection. Execution checks the primary session's `character_set_client`, `character_set_connection`, and `character_set_results`. If any differs from `utf8mb4`, the task reports `mysql_utf8mb4_required` to prevent loss of four-byte characters. Previews skip this check.
- The source table needs a single auto-increment primary key named `id`. Use a `DATE` column or an `INT` or `BIGINT` column containing Unix timestamps in seconds. Index the time column alone or use a composite index that starts with the time column followed by `id`.
- The task reads every column explicitly, including invisible MySQL columns. Column names must start with a letter or underscore and contain only letters, digits, and underscores. Grant read access to all columns and keep the schema stable throughout the run and any retries.
- Archive only days that no longer receive updates or backfills. All values must round-trip through UTF-8 JSON. Review foreign keys, cascading deletes, triggers, deduplication, and reporting dependencies. Disable competing cleanup jobs for the same table.
- Verification locks the day's rows. Schedule large runs during quiet periods and allow temporary disk space for both the largest daily archive and its downloaded copy.

## Installation

Before upgrading from v0.1.2, check the PHP and Yii requirements and read the [upgrade notes](CHANGELOG.md). Run these commands from the application root. Keep the repository for Yii2 frontend assets, such as Asset Packagist, and enable the `yiisoft/yii2-composer` plugin to register extension aliases.

```sh
composer require "sunvdong/yii2-data-archive:^0.2.0"

# Only required for Alibaba Cloud OSS
composer require "aliyuncs/oss-sdk-php:^2.4.1"
```

Commit `composer.json` and `composer.lock` with your application and run `composer install` during deployment.

## Configure the console application

Merge the following example into your console configuration, keeping your existing `db` and other components. The example uses local storage. Create a private, persistent directory outside the web root on a filesystem that supports hard links. Allow only the archive process to write there and keep the directory free of symbolic links. If several hosts run the task, use shared storage and the same database for locking.

```php
return [
    'timeZone' => 'Asia/Shanghai',
    'controllerMap' => [
        'data-archive' => \sunvdong\archive\commands\ArchiveController::class,
        'migrate' => [
            'class' => \yii\console\controllers\MigrateController::class,
            'migrationNamespaces' => ['sunvdong\archive\migrations'],
        ],
    ],
    'components' => [
        'dataArchiveMutex' => ['class' => \yii\mutex\MysqlMutex::class, 'db' => 'db'],
        'archiveStorage' => [
            'class' => \sunvdong\archive\storage\LocalStorage::class,
            'directory' => '/srv/private/archive',
        ],
        'dataArchive' => [
            'class' => \sunvdong\archive\DataArchiveService::class,
            'tasks' => [
                'access-log' => [
                    'table' => '{{%access_log}}',
                    'timeColumn' => 'created_at',
                    'keepDays' => 30,
                    'enabled' => true,
                ],
            ],
        ],
    ],
];
```

Review pending migrations before running `php yii migrate`. New installations run the table creation migration followed by the [chunk digest migration](migrations/m261230_000001_add_archive_chunk_hashes.php). Existing installations with `{{%data_archive}}` only need the latter. If the application wraps package migrations in local subclasses, add a subclass for the new migration and omit `migrationNamespaces` to avoid creating the table twice. Pause jobs during upgrades and refresh the schema cache before restarting. A new CRC64 archive reports `chunk_migration_required` if the migration is missing.

## Private Alibaba Cloud OSS storage

Replace the `archiveStorage` component above with the following configuration. Supply an `OssClient` instance or a closure that accepts the bucket name and returns the client. The closure can check the target environment before connecting.

```php
'archiveStorage' => [
    'class' => \sunvdong\archive\storage\OssStorage::class,
    'bucket' => getenv('DATA_ARCHIVE_BUCKET') ?: '',
    'prefix' => getenv('DATA_ARCHIVE_PREFIX') ?: '',
    'storageClass' => '', // Use the bucket default
    'multipartThreshold' => 100 * 1024 * 1024, // Optional, switch above 100 MiB compressed
    'partSize' => 16 * 1024 * 1024, // Optional, defaults to 16 MiB
    'client' => $ossClient,
],
```

Use a private bucket separate from any public CDN bucket. Give each environment its own prefix. Execution requires both a bucket and a prefix. A database preview can run without them.

Each monthly directory contains one file per archived day. The filename includes the date of the source data and the SHA-256 checksum of the compressed file.

```text
<prefix>/<task>/YYYY-MM/YYYY-MM-DD-<sha256>.jsonl.gz
```

The client needs permission to check whether an object exists, upload it with a private ACL, read the ACL, and download the object. Verify the bucket policy and effective permissions before running the task.

Use OSS lifecycle rules to expire files, for example after 180 days under a given prefix. Allow enough time for retries and recovery before an object expires.

### Automatic multipart uploads

By default, the driver uses [PutObject](https://help.aliyun.com/en/oss/developer-reference/putobject) for compressed files up to 100 MiB and [multipart upload](https://help.aliyun.com/en/oss/user-guide/multipart-upload) for larger files. Each day still produces one object. The task verifies it using the selected `verifyMode` before deleting any rows. Upload parts are independent of `batchSize`, `maxDelete` and SHA-256 digest chunks.

- Both settings take integer byte counts. Set `multipartThreshold` from 1 byte to 5 GiB and `partSize` from 100 KiB to 5 GiB. Use 64-bit PHP for large files. The driver sends sequential file ranges and increases the part size as needed to stay within 10,000 parts. It reports `oss_upload_too_large` if the object still exceeds that limit.
- The driver sets the storage class at initiation and requests a private ACL at [completion](https://help.aliyun.com/en/oss/developer-reference/completemultipartupload). Both requests ask OSS to prevent overwrites. Buckets with enabled or suspended versioning ignore this header, so restrict write access to the archive prefix.
- Grant [`oss:AbortMultipartUpload`](https://help.aliyun.com/en/oss/developer-reference/abortmultipartupload) on the archive prefix. The driver retries the current part up to twice on transient failures. The OSS SDK can retry each call internally. For example, SDK 2.7.3 can issue up to five requests per call on repeated HTTP 500 responses with its default settings. If a part or merge fails, the driver attempts to abort that upload and reports `oss_multipart_abort_failed` if cleanup fails. Configure a lifecycle rule to expire unfinished uploads after the longest expected upload time.
- Upload IDs are not persisted across processes. A rerun rechecks an existing object or restarts an unfinished upload from the first part. Database cleanup resumes from the last committed batch for verified snapshots.

### Set the storage class for new objects

Set `storageClass` on `archiveStorage`, for example `'storageClass' => 'IA'`. Omit it or pass an empty string to leave the `x-oss-storage-class` header unset. The driver accepts the case-sensitive values below and rejects other values before execution. Availability depends on the bucket region and OSS restrictions. See [PutObject](https://help.aliyun.com/en/oss/developer-reference/putobject).

| `storageClass` | Storage class | When a body download is required |
| --- | --- | --- |
| `Standard` | Standard | Immediate reads |
| `IA` | Infrequent Access | Immediate reads, retrieval fees may apply |
| `Archive` | Archive | Enable [archive direct reading](https://help.aliyun.com/en/oss/user-guide/archive-direct-reading/) or restore first |
| `ColdArchive` | Cold Archive | Restore first |
| `DeepColdArchive` | Deep Cold Archive | Restore first |

If you explicitly select `ColdArchive` or `DeepColdArchive`, set `'verifyMode' => 'crc64'` on the task. With the default or explicit `download` mode, execution reports `cold_storage_requires_crc64` before creating a snapshot, uploading, or deleting rows. Previews still report row counts. Other classes allow both modes. The driver does not infer the bucket's default class when the setting is empty.

This setting affects new uploads only. Retries reuse an existing object with the same key. Changing the setting leaves existing objects and the task's verification mode unchanged.

### Choose a verification mode

Set `'verifyMode' => 'crc64'` on an individual task in `dataArchive.tasks`. Omit it to keep the default `download` behavior.

| Mode | Initial verification | File used for row comparisons |
| --- | --- | --- |
| `download` | Download the object and check its compressed size and SHA-256. Requires immediate reads. | Downloaded copy |
| `crc64` | Compare the size and server-computed CRC-64/XZ from [HeadObject](https://help.aliyun.com/en/oss/developer-reference/headobject) with the compressed snapshot. No object body is downloaded. | Local snapshot after rechecking SHA-256 |

`crc64` requires 64-bit PHP and a compatible storage driver. OSS checks the environment prefix, private ACL, `Content-Length`, and `x-oss-hash-crc64ecma`, including when a retry finds an existing object. Missing or mismatched metadata stops deletion for that day. CRC64 checks transfer integrity but cannot confirm that the object can be downloaded. Both modes retain SHA-256, the full-day source check, and row comparisons within each deletion transaction.

### Resume CRC64 archives without a download

New CRC64 archives store the file's `crc64`, the row count per chunk (`chunk_size`, 1,000), and binary `chunk_hashes` in `data_archive`. Each 32-byte SHA-256 digest covers the ordered JSON Lines in a chunk, including their newlines. The archive remains a single compressed object per day.

- On resume, the task checks the original object's private ACL, size, and CRC64, then verifies every remaining chunk against the source. A mismatch anywhere blocks deletion even if the current limit is small. No persistent local snapshot or object restore is needed.
- Switching a checkpoint with chunk digests to `download` checks the original file's SHA-256 and all remaining chunk digests before the first deletion of the run.
- Each deletion batch stays within a chunk. If `batchSize` or `maxDelete` splits a chunk, the task hashes the remaining suffix of the verified chunk and commits it with the deletion and progress update. Both limits can change between runs. Completion clears `chunk_hashes` and retains the file's SHA-256 and CRC64.
- The `download` mode and legacy archives without chunk metadata still require downloading the original file and checking SHA-256. Switching a legacy task to `crc64` does not rebuild digests from remaining rows. Retrieval charges may apply. Restore frozen objects manually when a download is needed. Avoid rolling back migrations or mixing package versions during cleanup.

## Run a task

Omit the execution option or pass `--execute=0` to preview candidate dates and row counts. Previews skip uploads, deletions, and storage permission checks. Pass `--execute=1` to run cleanup. A bare `--execute`, an empty value, or `true` produces a usage error.

```sh
# Preview the first eligible day for each enabled task
php yii data-archive/run

# Preview one day
php yii data-archive/run access-log --date=2026-01-01

# Archives and deletes source rows. Review the preview and test recovery first.
php yii data-archive/run access-log --date=2026-01-01 --execute=1
```

Schedule the command in the host application. Running with `--execute=1` and no task or date processes all enabled tasks. A nonzero exit code means at least one task failed. Each task attempts up to 50 dates per run. Automatic date selection alternates between unfinished work and newly eligible days.

| Task option | Behavior |
| --- | --- |
| Task identifier | Start with a lowercase letter. Use up to 64 lowercase letters, digits, hyphens, or underscores. Enable only one task per table and keep the mapping stable. |
| `table`, `timeColumn` | Both are required. The table name supports Yii table prefixes. |
| `timeType` | Defaults to `timestamp` for integer Unix seconds. Use `date` for a `DATE` column. |
| `keepDays` | Defaults to 30. Retain today and the preceding 30 full calendar days in the console application's time zone. |
| `batchSize` | Rows per read or delete batch. Defaults to 3,000, which is also the maximum. |
| `maxDelete` | Deletion limit per task per run. Defaults to 1,000,000 rows, which is also the maximum. The first upload still covers the entire day. |
| `verifyMode` | Defaults to `download`. Choose `crc64` for a compatible driver. Local storage supports only `download`. |
| `enabled` | Defaults to off. Set the boolean value `true` to enable the task. |
| `handler` | Optional handler class. If omitted, the task uses the table's required handler or, for unprotected tables, `DefaultArchiveHandler`. |

## Custom handlers

Extend [DefaultArchiveHandler](src/handlers/DefaultArchiveHandler.php) or implement [ArchiveHandlerInterface](src/contracts/ArchiveHandlerInterface.php).

- `condition()` returns a stable Yii query condition shared by archiving, verification, and deletion.
- `beforeArchive($date)` runs inside the snapshot transaction. Use it for daily aggregates. Make writes idempotent because an upload failure can cause the hook to run again.
- `beforeDelete($rows)` runs inside each deletion transaction. Use the same database connection to preserve data that the live application still needs. Throw an exception to roll back the batch.

Let the task manage both transactions. Keep external writes out of both hooks.

For tables that require business logic, map the table name to the handler class in `dataArchive.requiredHandlers` and omit `handler` from the task. The handler's `CODE` constant must match the task identifier. The service rejects a mismatched table or identifier, and any explicit `handler` other than the bound class.

Other commands that need the full day's rows can coordinate through `dataArchiveMutex` using `DataArchive::lockName($code, $date)` and check the archive status.

For a custom storage driver, implement [ArchiveStorageInterface](src/contracts/ArchiveStorageInterface.php). To support CRC64, implement its subinterface [Crc64StorageInterface](src/contracts/Crc64StorageInterface.php). Check the checksum independently computed by the storage service and throw an exception on failure.

## Resume and recover

Look up the progress record by `archive_code` and `archive_date`.

| Status | Next step |
| --- | --- |
| `failed` | Retry only an empty placeholder with no snapshot or deletion progress. For `invalid_archive_state`, preserve the record and inspect the original file and progress. |
| `verified` | Resume deletion using the verified file. |
| `partial` | Resume from the last committed batch using the same file. |
| `complete` | Cleanup is finished for that day. |

The task bypasses the query cache on the primary connection. Each batch checks newly allocated IDs and locks the rows selected for deletion. A final locking read checks for matching rows left that day before marking it complete. Concurrent backfills can roll back the current batch. Earlier commits remain in place.

If verification fails, pause the task. Check the original archive, storage configuration, and remaining source rows. Correct the problem and rerun the same command. Once deletion has started, preserve the progress records, migration, and original archive. Rebuilding from the remaining rows would lose data. The package does not automatically restore rows to the source table.

## Use the file and storage classes independently

Composer can autoload [ArchiveFile](src/file/ArchiveFile.php), [LocalStorage](src/storage/LocalStorage.php), and [OssStorage](src/storage/OssStorage.php) without bootstrapping Yii. The full task uses Yii for queries, transactions, and locking. When constructing a local driver directly, pass a filesystem path. `DataArchiveService` resolves Yii aliases in application configuration.

```php
use sunvdong\archive\file\ArchiveFile;

$file = new ArchiveFile();
try {
    $count = $file->write($rows); // An array or an iterable that yields rows
    $metadata = $file->metadata(); // sha256 and file_size of the compressed file
    // Upload or copy $file->path() to persistent storage before cleanup.
} finally {
    $file->remove();
}
```

Call `checkConfig()` before using a driver directly. Download into a separate `ArchiveFile`, then call `verify($size, $sha256)` with the metadata saved at upload time. Use `batches($batchSize, $skip, $limit)` to read batches of JSON strings. Omit the last two arguments to read the entire file. Each call reopens the file, so set `$skip` to the number of rows already committed.

## Development and testing

Run `composer install` and `composer test` in the package directory. The suite uses in-memory SQLite, a private temporary directory, and an in-memory OSS client. It covers previews, date boundaries, resumable deletion, changes to archives and source rows, handler rollback, and permission errors. Verify MySQL row locks and real storage permissions in separate isolated environments.

Run `php tests/files.php` to test file handling and storage drivers without loading Yii. These checks are also part of `composer test`.

[GitHub Actions](.github/workflows/ci.yml) runs dependency audits, syntax checks, and tests on PHP 7.4, 8.3, and 8.5. A temporary MySQL 8.0 container verifies that archives include invisible columns.

## License

[MIT License](LICENSE) · Copyright (c) 2026 SunVdong
