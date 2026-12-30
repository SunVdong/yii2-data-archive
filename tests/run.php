<?php

use sunvdong\archive\commands\ArchiveController;
use sunvdong\archive\DataArchiveService;
use sunvdong\archive\handlers\DefaultArchiveHandler;
use sunvdong\archive\migrations\m261224_000001_create_data_archive;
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
    $source = new \sunvdong\archive\ArchiveSource('test_access', 'ts', 'timestamp', []);
    check(array_values($source->page($date, [], 1)->select) === ['id', 'ts', 'note'], 'explicit snapshot columns');
    check(!DataArchive::find()->exists() && !is_dir($root . '/access'), 'preview is read-only');
    command(['access', 'execute' => 'false'], false, 'invalid archive arguments');
    command(['date' => date('Y-m-d', $cutoff)] + $execute, false, 'task_failed');
    $lock = DataArchive::lockName('access', $date);
    $mutex = Yii::$app->get('dataArchiveMutex');
    $mutex->acquire($lock);
    command($execute, false, 'error=lock');
    $mutex->release($lock);
    command($execute, true, 'archive=partial count=1');
    $record = DataArchive::findOne(['archive_code' => 'access']);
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
    command($execute, true, 'archive=complete count=1');
    check($verified->refresh() && $verified->object_key === $legacyKey && array_keys($oss->objects) === [$legacyKey],
        'verified archive resumes with original daily key');
    check((int)(new Query())->from('audit')->scalar() === 2 && (int)(new Query())->from('test_events')->scalar() === 1
        && (int)DataArchive::find()->count() === 2 && $db->enableLogging && $db->enableProfiling,
        'filtered row retained, task progress isolated, logging restored');
    $migration->safeDown();
    check($db->getTableSchema('test_data_archive', true) === null, 'migration rollback');
} finally {
    FileHelper::removeDirectory($root);
}
