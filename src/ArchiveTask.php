<?php

namespace sunvdong\archive;

use sunvdong\archive\contracts\ArchiveHandlerInterface;
use sunvdong\archive\contracts\ArchiveStorageInterface;
use sunvdong\archive\contracts\Crc64StorageInterface;
use sunvdong\archive\file\ArchiveChunks;
use sunvdong\archive\file\ArchiveFile;
use sunvdong\archive\models\DataArchive;
use sunvdong\archive\storage\OssAbortFailedException;
use sunvdong\archive\storage\OssStorage;
use sunvdong\archive\storage\OssUploadTooLargeException;
use Yii;
use yii\base\Component;
use yii\db\Expression;

/**
 * 执行单张源表的归档任务，由 DataArchiveService 根据一个配置项创建。
 *
 * 按任务标识和日期加锁，先生成并校验整日归档，再按批次删除明细并同步更新进度。
 * 达到删除上限或中途失败时，下一次运行复用已校验的文件，避免用残缺明细覆盖整日归档。
 */
class ArchiveTask extends Component
{
    /** @var int 单次任务累计删除行数上限，也是未指定 maxDelete 时的默认值。 */
    const MAX_DELETE = 1000000;

    /** @var int 单批读取或删除的最大行数，限制内存占用和事务大小。 */
    const MAX_BATCH_SIZE = 3000;

    const VERIFY_DOWNLOAD = 'download';
    const VERIFY_CRC64 = 'crc64';

    /** @var string 稳定的任务标识，用于区分归档记录、日期锁和归档对象路径。 */
    public $code;

    /** @var string 已展开 Yii 表前缀的源表名，续跑时须与归档记录中的表名一致。 */
    public $table;

    /** @var string 决定记录所属自然日的时间字段，与主键 id 共同确定分页顺序。 */
    public $timeColumn;

    /** @var string 时间字段类型，date 表示数据库日期，timestamp 表示秒级 Unix 时间戳。 */
    public $timeType;

    /** @var int 数据库保留的完整自然日数，默认 30 天，另保留今天的数据。 */
    public $keepDays;

    /** @var ArchiveHandlerInterface 提供行筛选条件，并在归档前和每批删除前执行业务处理。 */
    public $handler;

    /** @var string 默认下载校验。新 CRC64 归档可通过元数据和分块摘要续跑。 */
    public $verifyMode = self::VERIFY_DOWNLOAD;

    /** @var ArchiveStorageInterface 上传整日归档并在清理前校验。 */
    public $storage;

    /** @var ArchiveSource|null 运行时按当前任务配置创建，供预览、归档和清理共用同一套查询规则。 */
    private $source;

    /** @var string|null 本次运行开始时计算的最早保留日期（Y-m-d），仅处理严格早于该日的记录。 */
    private $cutoff;

    public function run($date = '', $execute = false, $limit = self::MAX_DELETE, $batchSize = self::MAX_BATCH_SIZE, $onResult = null): array
    {
        $db = Yii::$app->db;
        $logging = $db->enableLogging;
        $profiling = $db->enableProfiling;
        $db->enableLogging = false;
        $db->enableProfiling = false;
        try {
            // 同一轮中相同 SQL 必须重新读取主库，尤其不能缓存锁定查询和已提交进度。
            return $db->useMaster(function ($db) use ($date, $execute, $limit, $batchSize, $onResult) {
                return $db->noCache(function () use ($date, $execute, $limit, $batchSize, $onResult) {
                    return $this->runWithoutSensitiveLogging($date, $execute, $limit, $batchSize, $onResult);
                });
            });
        } catch (\Throwable $exception) {
            throw new \RuntimeException('归档任务执行失败');
        } finally {
            $db->enableLogging = $logging;
            $db->enableProfiling = $profiling;
        }
    }

    private function runWithoutSensitiveLogging($date, $execute, $limit, $batchSize, $onResult): array
    {
        if (!is_bool($execute) || !$this->handler instanceof ArchiveHandlerInterface || $this->keepDays < 1
            || !ctype_digit((string)$limit) || !ctype_digit((string)$batchSize) || $limit < 1 || $batchSize < 1) {
            throw new \InvalidArgumentException('无效的归档参数');
        }
        if (!in_array($this->verifyMode, [self::VERIFY_DOWNLOAD, self::VERIFY_CRC64], true)
            || ($this->verifyMode === self::VERIFY_CRC64
                && (!$this->storage instanceof Crc64StorageInterface || PHP_INT_SIZE < 8))) {
            throw new \InvalidArgumentException('归档校验模式无效或不受支持');
        }
        $limit = min(self::MAX_DELETE, (int)$limit);
        $batchSize = min(self::MAX_BATCH_SIZE, (int)$batchSize);
        $cutoff = strtotime('-' . $this->keepDays . ' days');
        if ($cutoff === false || $cutoff >= time()) {
            throw new \InvalidArgumentException('归档保留天数无效');
        }
        $this->cutoff = date('Y-m-d', $cutoff);
        if ($date !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
            || date('Y-m-d', strtotime($date)) !== $date || $date >= $this->cutoff)) {
            throw new \RuntimeException('指定日期无效或尚未过期');
        }
        if ($execute && Yii::$app->db->getTransaction() !== null) {
            throw new \RuntimeException('不能在外部事务内执行归档');
        }
        if ($execute) {
            if (!in_array(Yii::$app->db->driverName, ['mysql', 'sqlite'], true)) {
                throw new \RuntimeException('不支持当前数据库的归档锁定方式');
            }
            if (Yii::$app->db->driverName === 'mysql') {
                // 数据到达 PHP 前就可能已被 MySQL 替换为问号，回读和摘要无法发现这种损失。
                $charsets = Yii::$app->db->createCommand(
                    'SELECT @@session.character_set_client, @@session.character_set_connection, @@session.character_set_results'
                )->queryOne(\PDO::FETCH_NUM);
                if ($charsets !== ['utf8mb4', 'utf8mb4', 'utf8mb4']) {
                    if ($onResult) {
                        $onResult(['date' => $date, 'status' => 'error', 'count' => 0, 'error' => 'mysql_utf8mb4_required']);
                    }
                    throw new \RuntimeException('归档连接必须使用 utf8mb4');
                }
            }
            $this->storage->checkConfig();
        }
        $this->source = new ArchiveSource($this->table, $this->timeColumn, $this->timeType, $this->handler->condition());
        $after = '';
        $results = [];
        $attempted = [];
        while ($limit > 0 && count($attempted) < 50) {
            $target = $date ?: $this->nextDate($attempted, $after);
            if (!$target) {
                break;
            }
            $attempted[] = $target;
            if (!$execute) {
                $results[] = ['date' => $target, 'status' => 'preview', 'count' => (int)$this->source->day($target)->count()];
                if ($onResult) {
                    $onResult(end($results));
                }
                break;
            }
            $committed = 0;
            $stage = 'lock';
            try {
                $result = $this->processDate($target, $limit, $batchSize, $committed, $stage);
            } catch (\Throwable $exception) {
                $result = ['date' => $target, 'status' => 'error', 'count' => $committed, 'error' => $stage];
            }
            if ($date === '' && $result['status'] === 'error'
                && !in_array($result['error'], ['lock', 'cold_storage_requires_crc64', 'chunk_migration_required'], true)) {
                try {
                    $this->deferFailedArchive($target, $result['error']);
                } catch (\Throwable $retryException) {
                    $result['error'] = 'retry_schedule';
                }
            }
            $results[] = $result;
            $limit -= $result['count'];
            if ($onResult) {
                $onResult($result);
            }
            if ($date !== '' && $result['status'] === 'error') {
                throw new \RuntimeException('日期处理失败');
            }
            if ($date !== '' || ($result['status'] !== 'error' && $result['status'] !== DataArchive::STATUS_COMPLETE)) {
                break;
            }
        }
        return $results;
    }

    // 交替处理未完成的归档和新到期的日期，避免少数长期失败的文件阻塞后续积压。
    private function nextDate(array $attempted, string &$after): ?string
    {
        $pending = DataArchive::find()->select('archive_date')
            ->where(['archive_code' => $this->code])
            ->andWhere(['<', 'archive_date', $this->cutoff])
            ->andWhere(['<>', 'status', DataArchive::STATUS_COMPLETE])
            ->andFilterWhere(['not in', 'archive_date', $attempted])
            ->orderBy(['updated_at' => SORT_ASC, 'archive_date' => SORT_ASC])->limit(1)->scalar();
        if ($pending !== false && count($attempted) % 2 === 0) {
            return $pending;
        }
        while (($candidate = $this->source->nextDate($this->cutoff, $after)) !== null) {
            $after = $candidate;
            if (in_array($candidate, $attempted, true)) {
                continue;
            }
            if ($pending !== false && DataArchive::find()->where($this->key($candidate))->exists()) {
                continue;
            }
            return $candidate;
        }
        return $pending === false ? null : $pending;
    }

    private function key(string $date): array
    {
        return ['archive_code' => $this->code, 'archive_date' => $date];
    }

    private function deferFailedArchive(string $date, string $stage): void
    {
        $max = (int)DataArchive::find()->where(['archive_code' => $this->code])->max('updated_at');
        $updatedAt = max(time(), $max + 1);
        Yii::$app->db->createCommand()->upsert(DataArchive::tableName(), $this->key($date) + [
            'table_name' => $this->table, 'bucket' => $this->storage->getBucket(),
            'status' => DataArchive::STATUS_FAILED, 'object_key' => '', 'record_count' => 0,
            'max_id' => 0, 'sha256' => '', 'file_size' => 0, 'deleted_count' => 0,
            'retry_count' => 1, 'last_error' => $stage, 'created_at' => time(), 'updated_at' => $updatedAt,
        ], [
            'updated_at' => $updatedAt, 'last_error' => $stage,
            'retry_count' => new Expression('[[retry_count]] + 1'),
        ])->execute();
    }

    private function processDate(string $date, int $limit, int $batchSize, int &$committed, string &$stage): array
    {
        $mutex = Yii::$app->get('dataArchiveMutex');
        $lock = DataArchive::lockName($this->code, $date);
        if (!$mutex->acquire($lock, 0)) {
            throw new \RuntimeException('日期正在处理：' . $date);
        }
        try {
            $archive = DataArchive::find()->where($this->key($date))->asArray()->one();
            if ($archive && $archive['table_name'] !== $this->table) {
                throw new \RuntimeException('归档任务与原表不一致');
            }
            if (!$archive && !$this->source->day($date)->exists()) {
                return ['date' => $date, 'status' => 'empty', 'count' => 0];
            }
            // failed 仅允许重试尚未登记快照的占位记录，不能覆盖已验证的整日对象。
            if ($archive && $archive['status'] === DataArchive::STATUS_FAILED
                && ((int)$archive['deleted_count'] !== 0 || (int)$archive['record_count'] !== 0
                    || (int)$archive['max_id'] !== 0 || (int)$archive['file_size'] !== 0
                    || $archive['object_key'] !== '' || $archive['sha256'] !== ''
                    || isset($archive['crc64']) || isset($archive['chunk_size']) || isset($archive['chunk_hashes']))) {
                return ['date' => $date, 'status' => 'error', 'count' => 0, 'error' => 'invalid_archive_state'];
            }
            $needsSnapshot = !$archive || $archive['status'] === DataArchive::STATUS_FAILED;
            // 只限制新快照。续跑使用原对象，可能已解冻或与当前上传类型不同。
            if ($needsSnapshot && $this->verifyMode === self::VERIFY_DOWNLOAD
                && $this->storage instanceof OssStorage && $this->storage->requiresCrc64ForUpload()) {
                return ['date' => $date, 'status' => 'error', 'count' => 0, 'error' => 'cold_storage_requires_crc64'];
            }
            if ($needsSnapshot && $this->verifyMode === self::VERIFY_CRC64) {
                $columns = DataArchive::getTableSchema()->columns;
                if (!isset($columns['crc64'], $columns['chunk_size'], $columns['chunk_hashes'])) {
                    return ['date' => $date, 'status' => 'error', 'count' => 0, 'error' => 'chunk_migration_required'];
                }
            }
            $stage = $needsSnapshot ? 'snapshot_or_upload' : 'verify_object';
            $reference = null;
            try {
                if ($needsSnapshot) {
                    $reference = new ArchiveFile();
                    $archive = $this->archive($date, $batchSize, $reference);
                } else {
                    $reference = $this->resumeObject($archive);
                }
                $stage = 'validate_source';
                $latestId = $this->source->latestId();
                $this->verifyRemaining($date, $archive);
                $skip = (int)$archive['deleted_count'];
                foreach ($this->verifiedBatches($date, $archive, $reference, $batchSize, $limit) as [$expected, $progress]) {
                    $stage = 'delete_batch';
                    $lastBatch = $committed + count($expected) === $limit;
                    $archive = $this->deleteBatch($date, $archive, $expected, $progress, $latestId, $lastBatch);
                    $committed = $archive['deleted_count'] - $skip;
                    $stage = 'validate_source';
                }
                return ['date' => $date, 'status' => $archive['status'], 'count' => $committed];
            } finally {
                if ($reference !== null) {
                    $reference->remove();
                }
            }
        } catch (OssAbortFailedException $exception) {
            $stage = 'oss_multipart_abort_failed';
            throw $exception;
        } catch (OssUploadTooLargeException $exception) {
            $stage = 'oss_upload_too_large';
            throw $exception;
        } catch (\Throwable $exception) {
            throw new \RuntimeException('日期归档处理失败');
        } finally {
            $mutex->release($lock);
        }
    }

    /**
     * 分两次事务完成归档，避免等待存储读写时持有数据库锁。先在一致性快照中生成汇总和文件，
     * 上传并校验后再锁定整日数据、复核指纹，防止把上传期间发生变化的日期标记为已验证。
     * 指纹覆盖整日源表，因为业务汇总可能还依赖 handler 排除的行。
     */
    private function archive(string $date, int $batchSize, ArchiveFile $reference): array
    {
        $db = Yii::$app->db;
        // CRC64 模式保留本地快照供逐行核对，下载模式另建快照，避免向原文件写入下载内容。
        $useLocalSnapshot = $this->verifyMode === self::VERIFY_CRC64;
        $file = $useLocalSnapshot ? $reference : new ArchiveFile();
        try {
            $snapshot = $db->beginTransaction($db->driverName === 'mysql' ? 'REPEATABLE READ' : null);
            try {
                $sourceHash = $this->sourceFingerprint($date, $batchSize);
                $this->handler->beforeArchive($date);
                if ($this->sourceFingerprint($date, $batchSize) !== $sourceHash) {
                    throw new \RuntimeException('汇总期间源数据发生变化');
                }
                $count = (int)$this->source->day($date)->count();
                $maxId = (int)$this->source->day($date)->max('id');
                if ($count === 0 || $maxId === 0) {
                    throw new \RuntimeException('没有可归档的记录');
                }
                $read = $file->write($this->snapshotRows($date, $batchSize, $maxId));
                if ($read !== $count || (int)$this->source->day($date)->count() !== $count || (int)$this->source->day($date)->max('id') !== $maxId) {
                    throw new \RuntimeException('归档期间源数据发生变化：' . $date);
                }
                $snapshot->commit();
            } catch (\Throwable $exception) {
                if ($snapshot->getIsActive()) {
                    $snapshot->rollBack();
                }
                throw $exception;
            }
            $metadata = $file->metadata();
            $key = $this->code . '/' . substr($date, 0, 7) . '/' . $date . '-' . $metadata['sha256'] . '.jsonl.gz';
            $archive = $this->key($date) + $metadata + [
                'bucket' => $this->storage->getBucket(),
                'object_key' => $this->storage->upload($file->path(), $key),
                'table_name' => $this->table, 'status' => DataArchive::STATUS_VERIFIED,
                'record_count' => $count, 'max_id' => $maxId, 'deleted_count' => 0,
                'last_error' => '', 'updated_at' => time(),
            ];
            if ($archive['bucket'] !== $this->storage->getBucket()) {
                throw new \RuntimeException('归档存储位置不一致');
            }
            if ($useLocalSnapshot) {
                $archive['crc64'] = $file->crc64();
                $this->storage->verifyCrc64($archive['object_key'], $metadata['file_size'], $archive['crc64']);
                $file->verify($metadata['file_size'], $metadata['sha256']);
                $archive['chunk_size'] = ArchiveChunks::ROWS;
                $archive['chunk_hashes'] = ArchiveChunks::fromFile($file, $count);
            } else {
                $this->downloadVerified($archive, $reference);
            }
            $transaction = $db->beginTransaction($db->driverName === 'mysql' ? 'REPEATABLE READ' : null);
            try {
                if ($db->driverName === 'mysql') {
                    $this->lockDateRows($date, $batchSize);
                }
                if ($this->sourceFingerprint($date, $batchSize) !== $sourceHash) {
                    throw new \RuntimeException('归档期间源数据发生变化');
                }
                $failed = DataArchive::updateAll($archive,
                    $this->key($date) + ['status' => DataArchive::STATUS_FAILED, 'deleted_count' => 0,
                        'record_count' => 0, 'max_id' => 0, 'file_size' => 0, 'object_key' => '', 'sha256' => '']);
                if (!$failed) {
                    $db->createCommand()->insert(DataArchive::tableName(), $archive + ['created_at' => time()])->execute();
                }
                $transaction->commit();
            } catch (\Throwable $exception) {
                $transaction->rollBack();
                throw $exception;
            }
            return $archive;
        } finally {
            if ($file !== $reference) {
                $file->remove();
            }
        }
    }

    /** 仅分页读取本次快照范围内的记录，避免将整日明细同时留在内存中。 */
    private function snapshotRows(string $date, int $batchSize, int $maxId): \Generator
    {
        $cursor = [];
        while ($rows = $this->source->page($date, $cursor, $batchSize)
            ->andWhere(['<=', 'id', $maxId])->all()) {
            yield from $rows;
            $cursor = end($rows);
        }
    }

    /** 老记录没有可信的分块摘要，只能回读原件。禁止用残缺的源记录补建摘要。 */
    private function resumeObject(array $archive): ?ArchiveFile
    {
        if ($archive['bucket'] !== $this->storage->getBucket()) {
            throw new \RuntimeException('归档存储位置不一致');
        }
        if (isset($archive['crc64']) || isset($archive['chunk_size']) || isset($archive['chunk_hashes'])) {
            $suffix = $archive['sha256'] . '.jsonl.gz';
            if (!isset($archive['crc64'], $archive['chunk_size'])
                || !preg_match('/^[0-9a-f]{64}$/D', $archive['sha256'])
                || substr($archive['object_key'], -strlen($suffix)) !== $suffix
                || !preg_match('/^(0|[1-9][0-9]{0,19})$/D', $archive['crc64'])) {
                throw new \RuntimeException('归档校验信息无效');
            }
            if ($this->verifyMode === self::VERIFY_CRC64) {
                $this->storage->verifyCrc64($archive['object_key'], (int)$archive['file_size'], $archive['crc64']);
                return null;
            }
        }
        $file = new ArchiveFile();
        try {
            $this->downloadVerified($archive, $file);
            return $file;
        } catch (\Throwable $exception) {
            $file->remove();
            throw $exception;
        }
    }

    private function downloadVerified(array $archive, ArchiveFile $file): void
    {
        $this->storage->download($archive['object_key'], $file->path());
        $file->verify((int)$archive['file_size'], $archive['sha256']);
    }

    /** 先核对所有剩余记录，再返回本轮可删除的批次。无下载副本时第二次读取仍须验证每块。 */
    private function verifiedBatches(string $date, array $archive, ?ArchiveFile $file, int $batchSize, int $limit): \Generator
    {
        $skip = (int)$archive['deleted_count'];
        $take = min($limit, (int)$archive['record_count'] - $skip);
        if ($file !== null) {
            $this->validateArchiveRows($date, $archive, $file, $batchSize);
            if (!isset($archive['crc64'])) {
                foreach ($file->batches($batchSize, $skip, $take) as $expected) {
                    yield [$expected, []];
                }
                return;
            }
        }
        if ($take === 0) {
            return;
        }
        $chunks = new ArchiveChunks($archive);
        $lines = function () use ($date, $archive, $batchSize, $file, $skip) {
            return $file === null ? $this->remainingLines($date, $archive, $batchSize) : $this->fileLines($file, $skip);
        };
        // 切换为 download 后仍需预检所有持久化摘要，不能只校验本轮待删块。
        $chunks->verify($lines());
        yield from $chunks->batches($lines(), $batchSize, $take);
    }

    private function remainingLines(string $date, array $archive, int $batchSize): \Generator
    {
        foreach ($this->snapshotRows($date, $batchSize, (int)$archive['max_id']) as $row) {
            yield ArchiveFile::encodeRow($row);
        }
    }

    private function fileLines(ArchiveFile $file, int $skip): \Generator
    {
        foreach ($file->batches(ArchiveChunks::ROWS, $skip) as $lines) {
            yield from $lines;
        }
    }

    private function sourceFingerprint(string $date, int $batchSize): string
    {
        $hash = hash_init('sha256');
        $cursor = [];
        do {
            $rows = $this->source->page($date, $cursor, $batchSize, true)->all();
            foreach ($rows as $row) {
                hash_update($hash, ArchiveFile::encodeRow($row) . "\n");
                $cursor = $row;
            }
        } while ($rows !== []);
        return hash_final($hash);
    }

    protected function lockDateRows(string $date, int $batchSize): void
    {
        $cursor = [];
        while ($rows = $this->lockDatePage($date, $cursor, $batchSize)) {
            $cursor = end($rows);
        }
    }

    protected function lockDatePage(string $date, array $cursor, int $batchSize): array
    {
        return $this->source->lockDatePage($date, $cursor, $batchSize);
    }

    private function verifyRemaining(string $date, array $archive): void
    {
        $deleted = (int)$archive['deleted_count'];
        $total = (int)$archive['record_count'];
        if ($deleted < 0 || $deleted > $total
            || !in_array($archive['status'], [DataArchive::STATUS_VERIFIED, DataArchive::STATUS_PARTIAL, DataArchive::STATUS_COMPLETE], true)
            || ($archive['status'] === DataArchive::STATUS_VERIFIED && $deleted !== 0)
            || ($archive['status'] === DataArchive::STATUS_PARTIAL && ($deleted === 0 || $deleted === $total))
            || ($archive['status'] === DataArchive::STATUS_COMPLETE && $deleted !== $total)) {
            throw new \RuntimeException('归档状态无效');
        }
        $count = (int)$this->source->day($date)->count();
        $max = (int)$this->source->day($date)->max('id');
        if ($count !== (int)$archive['record_count'] - (int)$archive['deleted_count'] || $max > (int)$archive['max_id']) {
            throw new \RuntimeException('源记录与归档进度不一致：' . $date);
        }
    }

    /** 开始删除前先核对所有剩余行，即使本轮限额只允许删除其中一部分。 */
    private function validateArchiveRows(string $date, array $archive, ArchiveFile $file, int $batchSize): void
    {
        $count = (int)$archive['deleted_count'];
        $cursor = [];
        foreach ($file->batches($batchSize, $count) as $expected) {
            $rows = $this->source->page($date, $cursor, count($expected))->all();
            $this->checkRows($rows, $expected);
            $cursor = end($rows);
            $count += count($expected);
        }
        if ($count !== (int)$archive['record_count']) {
            throw new \RuntimeException('归档记录数不一致');
        }
    }

    private function checkRows(array $rows, array $expected): void
    {
        if (count($rows) !== count($expected)) {
            throw new \RuntimeException('源记录数量不一致');
        }
        foreach ($rows as $index => $row) {
            if (ArchiveFile::encodeRow($row) !== $expected[$index]) {
                throw new \RuntimeException('源记录与归档内容不一致');
            }
        }
    }

    // 整日核对与批次删除之间仍可能有并发写入，因此在删除事务内锁定并再次核对本批记录。
    private function deleteBatch(string $date, array $archive, array $expected, array $progress, int $latestId, bool $lastBatch): array
    {
        $db = Yii::$app->db;
        $transaction = $db->beginTransaction($db->driverName === 'mysql' ? 'REPEATABLE READ' : null);
        try {
            if ($this->source->hasNewRows($date, $latestId)) {
                throw new \RuntimeException('归档边界外存在新记录');
            }
            $query = $this->source->page($date, [], count($expected))->andWhere(['<=', 'id', $archive['max_id']]);
            $rows = $this->source->lockedRows($query);
            $this->checkRows($rows, $expected);
            $this->handler->beforeDelete($rows);
            $ids = array_column($rows, 'id');
            $removed = $db->createCommand()->delete($this->table, ['id' => $ids])->execute();
            if ($removed !== count($ids)) {
                throw new \RuntimeException('删除数量与选中数量不符');
            }
            $total = (int)$archive['deleted_count'] + $removed;
            // 完成前必须用当前读锁住当日剩余范围，捕获预检后的并发插入及延迟提交。
            if ($lastBatch || $total === (int)$archive['record_count']) {
                $remaining = $this->source->day($date)->select('id')->limit(1);
                if ($total !== (int)$archive['record_count']) {
                    $remaining->andWhere(['>', 'id', $archive['max_id']]);
                }
                if ($this->source->lockedRows($remaining) !== []) {
                    throw new \RuntimeException('归档结束前仍有未核对记录');
                }
            }
            $progress += [
                'deleted_count' => $total,
                'status' => $total === (int)$archive['record_count']
                    ? DataArchive::STATUS_COMPLETE : DataArchive::STATUS_PARTIAL,
                'updated_at' => time(),
                'last_error' => '',
            ];
            if ($progress['status'] === DataArchive::STATUS_COMPLETE && isset($archive['crc64'])) {
                $progress['chunk_hashes'] = null;
            }
            $updated = DataArchive::updateAll($progress,
                $this->key($date) + ['deleted_count' => $archive['deleted_count'], 'status' => $archive['status']]);
            if ($updated !== 1) {
                throw new \RuntimeException('归档进度更新失败');
            }
            $transaction->commit();
            return $progress + $archive;
        } catch (\Throwable $exception) {
            $transaction->rollBack();
            throw $exception;
        }
    }
}
