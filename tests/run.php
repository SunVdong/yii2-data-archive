<?php

use sunvdong\archive\commands\ArchiveController;
use sunvdong\archive\DataArchiveService;
use sunvdong\archive\handlers\DefaultArchiveHandler;
use sunvdong\archive\migrations\m261224_000001_create_data_archive;
use sunvdong\archive\migrations\m261230_000001_add_archive_chunk_hashes;
use sunvdong\archive\models\DataArchive;
use sunvdong\archive\storage\LocalStorage;
use sunvdong\archive\storage\OssStorage;
use yii\console\Application;
use yii\db\Connection;
use yii\db\Query;
use yii\helpers\FileHelper;
use yii\mutex\FileMutex;

require __DIR__ . '/files.php';
require dirname(__DIR__) . '/vendor/yiisoft/yii2/Yii.php';

/** 在删除事务中模拟业务失败，测试保留行、事务回滚与已校验归档复用。 */
class LogHandler extends DefaultArchiveHandler
{
    /** @var string 受保护任务的固定名称。 */
    const CODE = 'filtered';

    /** @var bool 失败时插入的业务记录也必须回滚。 */
    public static $fail = true;

    public function condition(): array
    {
        return ['<>', 'note', 'keep'];
    }

    public function beforeDelete(array $rows): void
    {
        Yii::$app->db->createCommand()->insert('audit', ['id' => $rows[0]['id']])->execute();
        if (self::$fail) {
            throw new RuntimeException('sensitive-test-value');
        }
    }
}

function command(array $params, bool $success, string $expected): void
{
    ob_start();
    try {
        $exit = Yii::$app->runAction('data-archive/run', $params);
    } finally {
        $output = ob_get_clean();
    }
    if (($exit === 0) !== $success || strpos($output, $expected) === false
        || strpos($output, 'sensitive-test-value') !== false) {
        throw new RuntimeException("Expected $expected, received exit $exit and " . trim($output));
    }
    echo "PASS $expected\n";
}

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'archive-test-' . bin2hex(random_bytes(12));
if (!mkdir($root, 0700)) {
    throw new RuntimeException('temporary directory unavailable');
}
try {
    Yii::setAlias('@archiveTest', $root);
    new Application([
        'id' => 'archive-test',
        'basePath' => dirname(__DIR__),
        'timeZone' => 'Asia/Shanghai',
        'controllerMap' => ['data-archive' => ArchiveController::class],
        'components' => [
            'db' => ['class' => Connection::class, 'dsn' => 'sqlite::memory:', 'tablePrefix' => 'test_'],
            'cache' => ['class' => \yii\caching\ArrayCache::class],
            'dataArchiveMutex' => ['class' => FileMutex::class, 'mutexPath' => $root . '/locks'],
            'archiveStorage' => ['class' => LocalStorage::class, 'directory' => '@archiveTest'],
            'dataArchive' => [
                'class' => DataArchiveService::class,
                'tasks' => ['access' => [
                    'table' => '{{%access}}', 'timeColumn' => 'ts', 'enabled' => true, 'maxDelete' => 1,
                ]],
            ],
        ],
    ]);
    $db = Yii::$app->db;
    $migration = new m261224_000001_create_data_archive(['db' => $db, 'compact' => true]);
    $migration->safeUp();
    check((new DataArchive())->validate(['crc64', 'chunk_size']), 'model validates before chunk migration');
    $db->createCommand('CREATE TABLE test_access (id INTEGER PRIMARY KEY, ts INTEGER, note TEXT)')->execute();
    $db->createCommand('CREATE INDEX time_idx ON test_access(ts, id)')->execute();
    $date = date('Y-m-d', strtotime('-31 days'));
    $cutoff = strtotime('today -30 days');
    $db->createCommand()->batchInsert('test_access', ['id', 'ts', 'note'], [
        [1, $cutoff - 1, 'last'], [2, strtotime($date), "换行\n测试"], [3, $cutoff, null],
    ])->execute();
    $execute = ['access', 'date' => $date, 'execute' => '1'];
    $service = Yii::$app->get('dataArchive');
    $service->tasks['bad'] = ['table' => [], 'timeColumn' => 'ts', 'enabled' => true];
    command(['bad'], false, 'task_failed');
    command(['access'], true, 'archive=preview count=2');
    unset($service->tasks['bad']);
    $request = Yii::$app->request;
    $originalParams = $request->getParams();
    foreach (['--execute', '--execute=', '--execute=true'] as $option) {
        $request->setParams(['data-archive/run', $option]);
        command($request->resolve()[1], false, 'invalid archive arguments');
    }
    $request->setParams(['data-archive/run', 'access', '--execute=0']);
    command($request->resolve()[1], true, 'archive=preview count=2');
    $request->setParams($originalParams);
    $source = new \sunvdong\archive\ArchiveSource('test_access', 'ts', 'timestamp', []);
    check(array_values($source->page($date, [], 1)->select) === ['id', 'ts', 'note'], 'explicit snapshot columns');
    check(!DataArchive::find()->exists() && !is_dir($root . '/access'), 'preview is read-only');
    foreach (['crc64', 'unknown', null, true] as $invalid) {
        $service->tasks['access']['verifyMode'] = $invalid;
        command($execute, false, 'task_failed');
    }
    unset($service->tasks['access']['verifyMode']);
    check(!DataArchive::find()->exists() && !is_dir($root . '/access'), 'unsupported modes fail before upload');
    command(['access', 'execute' => 'false'], false, 'invalid archive arguments');
    command(['date' => date('Y-m-d', $cutoff)] + $execute, false, 'task_failed');
    $lock = DataArchive::lockName('access', $date);
    $mutex = Yii::$app->get('dataArchiveMutex');
    $mutex->acquire($lock);
    command($execute, false, 'error=lock');
    $mutex->release($lock);
    command($execute, true, 'archive=partial count=1');
    $record = DataArchive::findOne(['archive_code' => 'access']);
    $record->updateAttributes(['status' => DataArchive::STATUS_FAILED]);
    $broken = $record->attributes;
    command($execute, false, 'error=invalid_archive_state');
    check($record->refresh() && $record->attributes === $broken
        && (int)(new Query())->from('test_access')->count() === 2, 'failed cannot replace a partially deleted snapshot');
    $record->updateAttributes(['status' => DataArchive::STATUS_PARTIAL]);
    $invalidDates = [];
    for ($index = 1; $index <= 50; $index++) {
        $invalidDates[] = ['access', 'test_access', date('Y-m-d', strtotime("-$index days", strtotime($date))),
            'failed', 'invalid', 1];
    }
    $db->createCommand()->batchInsert(DataArchive::tableName(),
        ['archive_code', 'table_name', 'archive_date', 'status', 'object_key', 'updated_at'], $invalidDates)->execute();
    $attempts = $service->task('access')->run('', true);
    check(count($attempts) === 50 && count(array_filter($attempts, function ($item) {
        return ($item['error'] ?? '') === 'invalid_archive_state';
    })) === 50, 'automatic scheduler handles 50 invalid checkpoints');
    check($service->task('access')->run()[0]['date'] === $date && $record->refresh()
        && $record->status === DataArchive::STATUS_PARTIAL, 'invalid checkpoints do not starve valid progress');
    DataArchive::deleteAll(['archive_code' => 'access', 'status' => 'failed']);
    check($record->object_key === 'access/' . substr($date, 0, 7) . '/' . $date . '-' . $record->sha256 . '.jsonl.gz',
        'monthly directory with daily filename and checksum');
    $file = $root . '/' . $record->object_key;
    $bytes = file_get_contents($file);
    $lines = explode("\n", trim(gzdecode($bytes)));
    check(count($lines) === 2 && json_decode($lines[0], true)['id'] == 2
        && hash('sha256', $bytes) === $record->sha256, 'ordered, complete gzip snapshot');
    file_put_contents($file, str_repeat('x', strlen($bytes)));
    command($execute, false, 'verify_object');
    check((int)(new Query())->from('test_access')->count() === 2, 'corruption blocks deletion');
    file_put_contents($file, $bytes);
    $db->createCommand()->update('test_access', ['note' => 'changed'], ['id' => 1])->execute();
    command($execute, false, 'validate_source');
    $db->createCommand()->update('test_access', ['note' => 'last'], ['id' => 1])->execute();
    command($execute, true, 'archive=complete count=1');
    command($execute, true, 'archive=complete count=0');
    check(file_get_contents($file) === $bytes && (int)(new Query())->from('test_access')->scalar() === 3,
        'resume preserves original archive and recent rows');

    $db->createCommand('CREATE TABLE test_events (id INTEGER PRIMARY KEY, d DATE, note TEXT)')->execute();
    $db->createCommand('CREATE INDEX date_idx ON test_events(d)')->execute();
    $db->createCommand('CREATE TABLE audit (id INTEGER PRIMARY KEY)')->execute();
    $db->createCommand()->batchInsert('test_events', ['id', 'd', 'note'], [[1, $date, 'keep'], [2, $date, 'delete']])->execute();
    $oss = new MemoryOss();
    $service->storage = new OssStorage(['bucket' => 'test-private', 'prefix' => 'dev/logs', 'client' => $oss]);
    $events = ['table' => '{{%events}}', 'enabled' => true, 'timeColumn' => 'd', 'timeType' => 'date'];
    $service->tasks['filtered'] = $events + ['handler' => LogHandler::class];
    $brokenLoader = function ($class) {
        if ($class === 'BrokenArchiveHandler') {
            throw new RuntimeException('handler dependency missing');
        }
    };
    spl_autoload_register($brokenLoader, true, true);
    try {
        foreach (['MissingArchiveHandler', 'BrokenArchiveHandler', DefaultArchiveHandler::class, null] as $invalidHandler) {
            $service->requiredHandlers = ['test_events' => $invalidHandler];
            command(['access'], true, 'archive=empty');
            command(['filtered'], false, 'task_failed');
        }
    } finally {
        spl_autoload_unregister($brokenLoader);
    }
    $service->requiredHandlers = [];
    check($service->task('filtered')->handler instanceof LogHandler, 'optional custom handler');
    $service->requiredHandlers = ['test_events' => LogHandler::class];
    check($service->task('filtered')->handler instanceof LogHandler, 'explicit matching handler');
    foreach ([DefaultArchiveHandler::class, null] as $wrong) {
        $service->tasks['filtered']['handler'] = $wrong;
        command(['filtered'], false, 'task_failed');
    }
    unset($service->tasks['filtered']);
    $service->tasks['renamed'] = $events;
    command(['renamed'], false, 'task_failed');
    unset($service->tasks['renamed']);
    $service->tasks['filtered'] = $service->tasks['access'];
    unset($service->tasks['access']);
    command(['filtered'], false, 'task_failed');
    $service->tasks['filtered'] = $events;
    check($service->task('filtered')->handler instanceof LogHandler, 'required handler inferred from table and code');
    command(['filtered', 'date' => $date], true, 'archive=preview count=1');
    $execute[0] = 'filtered';
    $service->storage->storageClass = 'ColdArchive';
    command($execute, false, 'error=cold_storage_requires_crc64');
    $service->storage->storageClass = 'DeepColdArchive';
    $service->tasks['filtered']['verifyMode'] = 'download';
    command(['filtered', 'execute' => '1'], false, 'error=cold_storage_requires_crc64');
    check(!$oss->objects && !$oss->downloads && !$oss->heads
        && !DataArchive::find()->where(['archive_code' => 'filtered'])->exists()
        && (int)(new Query())->from('test_events')->count() === 2,
        'cold storage rejects implicit and explicit download before upload or progress changes');
    unset($service->tasks['filtered']['verifyMode']);
    $service->storage->storageClass = '';
    $oss->acl = 'public-read';
    command($execute, false, 'snapshot_or_upload');
    check(!DataArchive::find()->where(['archive_code' => 'filtered'])->exists(), 'unsafe ACL blocks verification');
    $oss->acl = 'private';
    command($execute, false, 'delete_batch');
    check(!(new Query())->from('audit')->exists() && (int)(new Query())->from('test_events')->count() === 2,
        'handler failure rolls back the batch');
    LogHandler::$fail = false;
    // 模拟升级前已完成校验、尚未清理的按日目录，续跑必须读取原对象。
    $verified = DataArchive::findOne(['archive_code' => 'filtered']);
    $legacyKey = 'dev/logs/filtered/' . str_replace('-', '/', $date) . '/' . $verified->sha256 . '.jsonl.gz';
    $oss->objects[$legacyKey] = $oss->objects[$verified->object_key];
    unset($oss->objects[$verified->object_key]);
    $verified->updateAttributes(['object_key' => $legacyKey]);
    $service->storage->prefix = 'other';
    command($execute, false, 'verify_object');
    $service->storage->prefix = 'dev/logs';
    $service->storage->storageClass = 'DeepColdArchive';
    if (PHP_INT_SIZE >= 8) {
        $service->tasks['filtered']['verifyMode'] = 'crc64';
        $legacyDay = date('Y-m-d', strtotime('-40 days'));
        $db->createCommand()->insert('test_events', ['id' => 7, 'd' => $legacyDay, 'note' => 'delete'])->execute();
        command(['date' => $legacyDay] + $execute, false, 'chunk_migration_required');
    }
    $chunkMigration = new m261230_000001_add_archive_chunk_hashes(['db' => $db, 'compact' => true]);
    $chunkMigration->safeUp();
    $db->schema->refreshTableSchema('{{%data_archive}}');
    $invalidModel = new DataArchive(['crc64' => 'invalid', 'chunk_size' => 0]);
    check(!$invalidModel->validate(['crc64', 'chunk_size']) && $invalidModel->hasErrors('crc64')
        && $invalidModel->hasErrors('chunk_size'), 'model validates new fields after migration');
    command($execute, true, 'archive=complete count=1');
    check($verified->refresh() && $verified->object_key === $legacyKey && array_keys($oss->objects) === [$legacyKey],
        'verified archive resumes with original daily key');
    check((int)(new Query())->from('audit')->scalar() === 2
        && (int)(new Query())->from('test_events')->where(['d' => $date])->scalar() === 1
        && (int)DataArchive::find()->count() === 2 && $db->enableLogging && $db->enableProfiling,
        'filtered row retained, task progress isolated, logging restored');
    check($oss->downloads === 2 && $oss->heads === 0, 'legacy verified archive downloads after migration and mode change');
    if (PHP_INT_SIZE >= 8) {
        command($execute, true, 'archive=complete count=0');
        check($oss->downloads === 3 && !$oss->heads, 'legacy archive still requires a verified download');
        unset($service->tasks['filtered']['verifyMode']);
        require __DIR__ . '/chunks.php';
        $oss = new MemoryOss();
        $service->storage = new OssStorage(['bucket' => 'test-private', 'prefix' => 'dev/logs', 'client' => $oss]);
        $service->tasks['crc'] = [
            'table' => '{{%access}}', 'timeColumn' => 'ts', 'enabled' => true,
            'verifyMode' => 'crc64', 'batchSize' => 1, 'maxDelete' => 1,
        ];
        $db->createCommand()->batchInsert('test_access', ['id', 'ts', 'note'], [
            [4, strtotime($date), 'a'], [5, strtotime($date), 'b'],
        ])->execute();
        $execute[0] = 'crc';
        $service->storage->storageClass = 'ColdArchive';
        command(['crc', 'date' => $date], true, 'archive=preview count=2');
        check(!$oss->objects && !$oss->heads && !$oss->downloads, 'CRC64 preview does not touch storage');
        $oss->acl = 'public-read';
        command($execute, false, 'snapshot_or_upload');
        check(!$oss->heads, 'CRC64 rejects public ACL before HEAD');
        $oss->acl = 'private';
        foreach ([
            ['Content-Length' => '1'],
            ['X-Oss-Hash-Crc64ecma' => null],
            ['X-Oss-Hash-Crc64ecma' => '0'],
        ] as $override) {
            $oss->metadataOverride = $override;
            command($execute, false, 'snapshot_or_upload');
        }
        $criteria = ['archive_code' => 'crc', 'archive_date' => $date];
        $remaining = (new Query())->from('test_access')->where(['ts' => strtotime($date)]);
        check(!DataArchive::findOne($criteria) && (int)$remaining->count() === 2 && $oss->downloads === 0,
            'invalid metadata blocks verification and deletion without download fallback');
        $oss->metadataOverride = [];
        command($execute, true, 'archive=partial count=1');
        $partial = DataArchive::findOne($criteria);
        $original = $oss->objects[$partial->object_key];
        $tail = explode("\n", gzdecode($original))[1] . "\n";
        check($partial->chunk_hashes === hash('sha256', $tail, true) && (int)$partial->chunk_size === 1000
            && ctype_digit($partial->crc64), 'partial block stores only the verified suffix digest');
        check(count($oss->objects) === 1 && $oss->heads === 4 && $oss->downloads === 0
            && hash('sha256', $original) === $partial->sha256 && (int)$remaining->count() === 1,
            'CRC64 rechecks existing object, retains SHA-256 and deletes from local snapshot');
        $oss->objects[$partial->object_key] = str_repeat('x', strlen($original));
        command($execute, false, 'verify_object');
        $oss->objects[$partial->object_key] = $original;
        $db->createCommand()->update('test_access', ['note' => 'changed'], ['id' => 5])->execute();
        command($execute, false, 'validate_source');
        check($partial->refresh() && (int)$partial->deleted_count === 1 && (int)$remaining->count() === 1,
            'CRC64 resume rejects corruption and changed rows without advancing progress');
        $db->createCommand()->update('test_access', ['note' => 'b'], ['id' => 5])->execute();
        // 已解冻的原对象可以下载，之后的上传配置不应阻止 partial 续跑。
        $service->tasks['crc']['verifyMode'] = 'download';
        command($execute, true, 'archive=complete count=1');
        check($oss->downloads === 1 && $oss->heads === 6 && !$remaining->exists()
            && $partial->refresh() && $partial->chunk_hashes === null && ctype_digit($partial->crc64),
            'explicit download checks SHA-256 and releases completed chunk hashes');

        $earlier = date('Y-m-d', strtotime('-32 days'));
        $service->storage->storageClass = 'DeepColdArchive';
        $service->tasks['crc']['verifyMode'] = 'crc64';
        $db->createCommand()->insert('test_access', ['id' => 6, 'ts' => strtotime($earlier), 'note' => 'c'])->execute();
        command(['date' => $earlier] + $execute, true, 'archive=complete count=1');
        check($oss->downloads === 1 && $oss->heads === 7, 'CRC64 completes a full day without downloading');
    }
    foreach (['Standard', 'IA', 'Archive'] as $index => $class) {
        $service->storage->storageClass = $class;
        $day = date('Y-m-d', strtotime('-' . (33 + $index) . ' days'));
        $db->createCommand()->insert('test_events', ['id' => 10 + $index, 'd' => $day, 'note' => 'delete'])->execute();
        command(['filtered', 'date' => $day, 'execute' => '1'], true, 'archive=complete count=1');
    }
    $cacheDate = date('Y-m-d', strtotime('-41 days'));
    $db->createCommand()->batchInsert('test_events', ['id', 'd', 'note'], [
        [21, $cacheDate, 'a'], [22, $cacheDate, 'b'], [23, $cacheDate, 'c'],
    ])->execute();
    $service->tasks['filtered']['batchSize'] = 1;
    $multipart = new MultipartOss();
    $service->storage = new OssStorage(['bucket' => 'test-private', 'prefix' => 'dev/logs',
        'client' => $multipart, 'multipartThreshold' => 1]);
    $multipart->failComplete = true;
    command(['filtered', 'date' => $cacheDate, 'execute' => '1'], false, 'error=snapshot_or_upload');
    check(!$multipart->objects && $multipart->aborted === 1 && !$multipart->downloads
        && !DataArchive::findOne(['archive_code' => 'filtered', 'archive_date' => $cacheDate])
        && (int)(new Query())->from('test_events')->where(['d' => $cacheDate])->count() === 3,
        'failed merge aborts before verification or deletion');
    $multipart->failAbort = true;
    command(['filtered', 'execute' => '1'], false, 'error=oss_multipart_abort_failed');
    $placeholder = DataArchive::findOne(['archive_code' => 'filtered', 'archive_date' => $cacheDate]);
    check($placeholder && $placeholder->status === DataArchive::STATUS_FAILED
        && $placeholder->object_key === '' && (int)$placeholder->deleted_count === 0,
        'automatic failure leaves a retryable placeholder');
    $multipart->failComplete = $multipart->failAbort = false;
    $db->cache(function ($db) use ($cacheDate) {
        command(['filtered', 'date' => $cacheDate, 'execute' => '1'], true, 'archive=complete count=3');
        check($db->getQueryCacheInfo(null, null) !== null, 'outer query cache restored after three delete batches');
    });
    check($multipart->completed === 1 && $multipart->downloads === 1
        && $placeholder->refresh() && $placeholder->status === DataArchive::STATUS_COMPLETE
        && (int)$placeholder->deleted_count === 3, 'retry updates the empty placeholder in place');
    try {
        (new m261230_000001_add_archive_chunk_hashes(['db' => $db, 'compact' => true]))->safeDown();
        check(false, 'SQLite must refuse standalone chunk rollback');
    } catch (RuntimeException $e) {
        check(strpos($e->getMessage(), 'SQLite') !== false
            && isset($db->getTableSchema('test_data_archive', true)->columns['chunk_hashes']),
            'SQLite standalone rollback leaves the schema intact');
    }
    $migration->safeDown();
    check($db->getTableSchema('test_data_archive', true) === null, 'migration rollback');
} finally {
    FileHelper::removeDirectory($root);
}
