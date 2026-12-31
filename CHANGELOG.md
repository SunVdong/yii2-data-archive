# Changelog

## v0.2.0

### Upgrade

- Upgrade to PHP 7.4 or later and Yii 2.0.56 or later within the 2.x series. Earlier Yii versions are affected by security advisories.
- Pause archive jobs. Configure the Yii MySQL connection for `utf8mb4`. Execution checks the client, connection and result character sets on the primary session before accessing storage.
- Apply [m261230_000001_add_archive_chunk_hashes](migrations/m261230_000001_add_archive_chunk_hashes.php) after the original table migration and refresh the schema cache. New CRC64 snapshots require these columns. Preserve existing progress and objects. Avoid running mixed package versions.
- Check scheduled commands for an explicit `--execute=1`. A bare flag now returns a usage error. Omitting the flag still previews.

### Storage and verification

- Added OSS storage classes Standard, IA, Archive, ColdArchive and DeepColdArchive. Explicit ColdArchive and DeepColdArchive uploads require CRC64 verification.
- Kept `download` as the default. Opt into per-task `crc64` on 64-bit PHP to compare OSS object metadata and resume with SHA-256 chunk digests stored in the archive table. Legacy checkpoints without digests still require downloading the original object.
- Check every remaining digest before deleting any rows, including after a switch to `download`. Commit partial chunk progress with the deletion and release digests on completion.
- Automatically switch to multipart OSS uploads above 100 MiB compressed. Configure `multipartThreshold` and `partSize` in bytes. Large archives still produce one private object. Grant `oss:AbortMultipartUpload` for cleanup and configure a lifecycle rule for interrupted uploads. The driver retries transient part failures in-process and restarts unmerged uploads on the next run.

### Cleanup

- Bypass Yii query caching during archive operations. Check for new IDs above the preflight maximum in each batch. Lock and check the remaining range at the last batch of each run, including runs stopped by `maxDelete`.
- Reject inconsistent `failed` records with `invalid_archive_state` and preserve verified snapshots. Empty failure placeholders remain retryable.
- Keep unrelated tasks runnable when a required handler is missing or lacks a `CODE` constant. Continue enforcing table and task bindings for protected sources.

## v0.1.2

See the [release documentation](https://github.com/SunVdong/yii2-data-archive/blob/v0.1.2/README.md) for the download-only workflow.
