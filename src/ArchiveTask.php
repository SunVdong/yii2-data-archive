<?php

namespace sunvdong\archive;

use sunvdong\archive\contracts\ArchiveHandlerInterface;
use sunvdong\archive\contracts\ArchiveStorageInterface;
use sunvdong\archive\file\ArchiveFile;
use sunvdong\archive\models\DataArchive;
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

    /** @var ArchiveStorageInterface 上传整日归档，首次清理及续跑前均通过该组件下载并校验文件。 */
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
            // 进度与源记录必须来自同一主库，避免读到延迟副本后重复归档或错误续跑。
            return $db->useMaster(function () use ($date, $execute, $limit, $batchSize, $onResult) {
                return $this->runWithoutSensitiveLogging($date, $execute, $limit, $batchSize, $onResult);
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
                if ($date === '' && $stage !== 'lock') {
                    try {
                        $this->deferFailedArchive($target, $stage);
                    } catch (\Throwable $retryException) {
                        $result['error'] = 'retry_schedule';
                    }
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
            $needsSnapshot = !$archive || $archive['status'] === DataArchive::STATUS_FAILED;
            $stage = $needsSnapshot ? 'snapshot_or_upload' : 'verify_object';
            $download = new ArchiveFile();
            try {
                if ($needsSnapshot) {
                    $archive = $this->archive($date, $batchSize, $download);
                } else {
                    $this->downloadVerified($archive, $download);
                }
                $stage = 'validate_source';
                $this->verifyRemaining($date, $archive);
                $this->validateArchiveRows($date, $archive, $download, $batchSize);

                $skip = (int)$archive['deleted_count'];
                $take = min($limit, (int)$archive['record_count'] - $skip);
                foreach ($download->batches($batchSize, $skip, $take) as $expected) {
                    $stage = 'delete_batch';
                    $archive = $this->deleteBatch($date, $archive, $expected);
                    $committed = $archive['deleted_count'] - $skip;
                }
                return ['date' => $date, 'status' => $archive['status'], 'count' => $committed];
            } finally {
                $download->remove();
            }
        } catch (\Throwable $exception) {
            throw new \RuntimeException('日期归档处理失败');
        } finally {
            $mutex->release($lock);
        }
    }

    /**
     * 分两次事务完成归档，避免等待存储读写时持有数据库锁。先在一致性快照中生成汇总和文件，
     * 上传并下载校验后再锁定整日数据、复核指纹，防止把上传期间发生变化的日期标记为已验证。
     * 指纹覆盖整日源表，因为业务汇总可能还依赖 handler 排除的行。
     */
    private function archive(string $date, int $batchSize, ArchiveFile $download): array
    {
        $db = Yii::$app->db;
        $file = new ArchiveFile();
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
            $this->downloadVerified($archive, $download);
            $transaction = $db->beginTransaction($db->driverName === 'mysql' ? 'REPEATABLE READ' : null);
            try {
                if ($db->driverName === 'mysql') {
                    $this->lockDateRows($date, $batchSize);
                }
                if ($this->sourceFingerprint($date, $batchSize) !== $sourceHash) {
                    throw new \RuntimeException('归档期间源数据发生变化');
                }
                $failed = DataArchive::updateAll($archive,
                    $this->key($date) + ['status' => DataArchive::STATUS_FAILED]);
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
            $file->remove();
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

    /** 首次归档和续跑均从存储下载副本，使用上传前记录的大小和摘要校验。 */
    private function downloadVerified(array $archive, ArchiveFile $download): void
    {
        if ($archive['bucket'] !== $this->storage->getBucket()) {
            throw new \RuntimeException('归档存储位置不一致');
        }
        $this->storage->download($archive['object_key'], $download->path());
        $download->verify((int)$archive['file_size'], $archive['sha256']);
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
    private function deleteBatch(string $date, array $archive, array $expected): array
    {
        $db = Yii::$app->db;
        $transaction = $db->beginTransaction($db->driverName === 'mysql' ? 'REPEATABLE READ' : null);
        try {
            if ($db->driverName === 'mysql') {
                $extra = $this->source->lockedRows($this->source->day($date)->select('id')
                    ->andWhere(['>', 'id', $archive['max_id']])->limit(1));
                if ($extra !== []) {
                    throw new \RuntimeException('归档边界外存在新记录');
                }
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
            $progress = [
                'deleted_count' => $total,
                'status' => $total === (int)$archive['record_count']
                    ? DataArchive::STATUS_COMPLETE : DataArchive::STATUS_PARTIAL,
                'updated_at' => time(),
                'last_error' => '',
            ];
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
