# Yii2 Data Archive

**English** · [简体中文](README.zh-CN.md)

Archive append-only MySQL logs one calendar day at a time. Each archive is a gzip-compressed JSON Lines file with one source row per line.

Before deleting any rows, the task reads the archive back and verifies its size, SHA-256 checksum, and contents against the source table. Each batch of deletions and its progress update commit in the same transaction, so an interrupted run can resume safely. **Commands preview by default.**

## Requirements

- Use PHP 7.2 or later, Yii 2.0.49.4 or later in the 2.x series, and MySQL InnoDB with PDO MySQL. Reserve SQLite for isolated, single-process tests.
- The source table needs a single auto-increment primary key named `id`. Use a `DATE` column or an `INT` or `BIGINT` column containing Unix timestamps in seconds. Index the time column alone or use a composite index that starts with the time column followed by `id`.
- The task reads every column explicitly, including invisible MySQL columns. Column names must start with a letter or underscore and contain only letters, digits, and underscores. Grant read access to all columns and keep the schema stable throughout the run and any retries.
- Archive only days that no longer receive updates or backfills. All values must round-trip through UTF-8 JSON. Review foreign keys, cascading deletes, triggers, deduplication, and reporting dependencies. Disable competing cleanup jobs for the same table.
- Verification locks the day's rows. Schedule large runs during quiet periods and allow temporary disk space for both the largest daily archive and its downloaded copy.

## Installation

Add the GitHub repository to your application's `composer.json`. Keep any existing repositories for Yii2 frontend assets, such as Asset Packagist.

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/SunVdong/yii2-data-archive.git"
        }
    ]
}
```

Install the latest stable release with Composer. Enable the `yiisoft/yii2-composer` plugin so Yii can register the extension aliases.

```sh
composer require sunvdong/yii2-data-archive

# Only required for Alibaba Cloud OSS
composer require "aliyuncs/oss-sdk-php:^2.4.1"
```

Commit `composer.json` and `composer.lock` with your application. Run `composer install` during deployment.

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

Review the pending migrations before running `php yii migrate` in the target environment. This package creates one table, `{{%data_archive}}`. If the application already has a migration that extends the package migration, omit the `migrationNamespaces` entry to avoid creating the table twice.

## Private Alibaba Cloud OSS storage

Replace the `archiveStorage` component above with the following configuration. Supply an `OssClient` instance or a closure that accepts the bucket name and returns the client. The closure can check the target environment before connecting.

```php
'archiveStorage' => [
    'class' => \sunvdong\archive\storage\OssStorage::class,
    'bucket' => getenv('DATA_ARCHIVE_BUCKET') ?: '',
    'prefix' => getenv('DATA_ARCHIVE_PREFIX') ?: '',
    'client' => $ossClient,
],
```

Use a private bucket separate from any public CDN bucket. Give each environment its own prefix. Execution requires both a bucket and a prefix. A database preview can run without them.

Each monthly directory contains one file per archived day. The filename includes the date of the source data and the SHA-256 checksum of the compressed file.

```text
<prefix>/<task>/YYYY-MM/YYYY-MM-DD-<sha256>.jsonl.gz
```

The client needs permission to check whether an object exists, upload it with a private ACL, read the ACL, and download the object. Verify the bucket policy and effective permissions before running the task. **Choose a storage class that supports immediate reads.** The task downloads each object as soon as it uploads it.

Use OSS lifecycle rules to expire files, for example after 180 days under a given prefix. Allow enough time for retries and recovery before an object expires.

## Run a task

A preview reports the candidate date and row count. It does not upload files, delete rows, or test storage permissions.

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

For a custom storage driver, implement [ArchiveStorageInterface](src/contracts/ArchiveStorageInterface.php). The driver manages access, prevents overwrites, and handles reads and writes. The task verifies the downloaded copy.

## Resume and recover

Look up the progress record by `archive_code` and `archive_date`.

| Status | Next step |
| --- | --- |
| `failed` | Retry the task. It can generate a new archive. |
| `verified` | Resume deletion using the verified file. |
| `partial` | Resume from the last committed batch using the same file. |
| `complete` | Cleanup is finished for that day. |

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
