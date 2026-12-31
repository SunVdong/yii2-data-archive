<?php

use sunvdong\archive\ArchiveSource;
use sunvdong\archive\DataArchiveService;
use sunvdong\archive\handlers\DefaultArchiveHandler;
use sunvdong\archive\models\DataArchive;
use sunvdong\archive\storage\OssStorage;

/** 仅在测试专用实例中用另一个会话模拟归档期间提交的日志。 */
class ConcurrentLogHandler extends DefaultArchiveHandler
{
    public static $onDelete;

    public function beforeDelete(array $rows): void
    {
        (self::$onDelete)();
    }
}

(function () {
    $db = Yii::$app->db;
    $other = new PDO($db->dsn, $db->username, $db->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $other->exec('SET SESSION innodb_lock_wait_timeout=1');
    $db->createCommand('CREATE TABLE safety_log (
        id BIGINT AUTO_INCREMENT PRIMARY KEY, ts INT NOT NULL, note VARCHAR(100), INDEX time_idx(ts,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();
    $client = new MemoryOss();
    $service = new DataArchiveService([
        'storage' => new OssStorage(['bucket' => 'private', 'prefix' => 'dev', 'client' => $client]),
        'tasks' => ['safety' => ['table' => 'safety_log', 'timeColumn' => 'ts', 'enabled' => true]],
    ]);
    $run = function ($date, $expected) use ($service) {
        $ok = $service->run('safety', $date, true, function ($result) use (&$report) {
            $report = $result;
        });
        check($ok === ($expected === 'complete') && ($report['error'] ?? $report['status']) === $expected,
            "MySQL safety $date $expected");
    };
    $note = "中\u{1F600}\u{20000}";
    foreach (['download' => '2020-01-01', 'crc64' => '2020-01-02'] as $mode => $date) {
        $service->tasks['safety']['verifyMode'] = $mode;
        $db->createCommand()->insert('safety_log', ['ts' => strtotime($date), 'note' => $note])->execute();
        $uploads = count($client->objects);
        foreach (['SET NAMES utf8', 'SET SESSION character_set_results = latin1'] as $sql) {
            try {
                $db->createCommand($sql)->execute();
                $run($date, 'mysql_utf8mb4_required');
            } finally {
                $db->createCommand('SET NAMES utf8mb4')->execute();
            }
            check(count($client->objects) === $uploads && $db->createCommand('SELECT note FROM safety_log')->queryScalar() === $note,
                "$mode rejected lossy charset before upload or deletion");
        }
        $run($date, 'complete');
        $object = DataArchive::findOne(['archive_code' => 'safety', 'archive_date' => $date])->object_key;
        check(json_decode(gzdecode($client->objects[$object]), true)['note'] === $note, "$mode preserved four-byte characters");
    }

    $date = '2020-01-03';
    $rows = [];
    for ($i = 0; $i < 6000; $i++) {
        $rows[] = [strtotime($date) + $i, 'old'];
    }
    $db->createCommand()->batchInsert('safety_log', ['ts', 'note'], $rows)->execute();
    $source = new ArchiveSource('safety_log', 'ts', 'timestamp', []);
    $last = $source->latestId();
    $reads = function () use ($db) {
        return (int)$db->createCommand("SHOW SESSION STATUS LIKE 'Handler_read_next'")->queryOne()['Value'];
    };
    $tx = $db->beginTransaction('REPEATABLE READ');
    try {
        $before = $reads();
        check(!$source->hasNewRows($date, $last), 'no new rows in checked day');
        $delta = $reads() - $before;
        check($delta < 10, "boundary check avoids full-day scan ($delta next reads)");
        $source->lockedRows($source->page($date, [], 1)->andWhere(['<=', 'id', $last]));
        $other->beginTransaction();
        check($other->exec("UPDATE safety_log SET note='tail' WHERE id=$last") === 1, 'batch leaves tail unlocked');
        $other->rollBack();
        $other->exec("INSERT INTO safety_log(ts,note) VALUES (".strtotime('2020-01-04').",'next')");
    } finally {
        $tx->rollBack();
    }
    check(!$source->hasNewRows($date, $last), 'new records outside the day do not block cleanup');
    $other->exec("INSERT INTO safety_log(ts,note) VALUES (".strtotime('2020-01-03 20:00').",'late')");
    check($source->hasNewRows($date, $last), 'late insert in the day detected');

    $service->tasks['safety']['verifyMode'] = 'download';
    $service->tasks['safety']['handler'] = ConcurrentLogHandler::class;
    ConcurrentLogHandler::$onDelete = function () use ($other) {
        $other->exec("INSERT INTO safety_log(ts,note) VALUES (".strtotime('2020-01-04 01:00').",'during')");
    };
    $run('2020-01-04', 'delete_batch');
    $record = DataArchive::findOne(['archive_code' => 'safety', 'archive_date' => '2020-01-04']);
    check((int)$source->day('2020-01-04')->count() === 2 && $record->status === 'verified'
        && (int)$record->deleted_count === 0, 'concurrent insert blocks completion and rolls back final delete');
    $service->tasks['safety']['maxDelete'] = 1;
    $lateDate = '2020-01-06';
    $db->createCommand()->batchInsert('safety_log', ['ts', 'note'], [
        [strtotime($lateDate), 'first'], [strtotime($lateDate) + 1, 'second'], [strtotime($lateDate) + 2, 'third'],
    ])->execute();
    $service->tasks['safety']['handler'] = DefaultArchiveHandler::class;
    check($service->run('safety', $lateDate, true, function ($result) {})
        && (int)$source->day($lateDate)->count() === 2, 'prepare partial checkpoint for delayed insert');
    $service->tasks['safety']['handler'] = ConcurrentLogHandler::class;
    $record = DataArchive::findOne(['archive_code' => 'safety', 'archive_date' => $lateDate]);
    $other->beginTransaction();
    $other->exec("INSERT INTO safety_log(ts,note) VALUES (".strtotime('2020-01-06 02:00').",'delayed')");
    $db->createCommand()->insert('safety_log', ['ts' => strtotime('2020-01-07'), 'note' => 'newer'])->execute();
    ConcurrentLogHandler::$onDelete = function () use ($other) {
        $other->commit();
    };
    $run($lateDate, 'delete_batch');
    check((int)$source->day($lateDate)->count() === 3 && $record->refresh()
        && (int)$record->deleted_count === 1, 'late commit below the global ID boundary blocks a partial run');
    ConcurrentLogHandler::$onDelete = null;
})();
