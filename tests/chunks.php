<?php

use sunvdong\archive\DataArchiveService;
use sunvdong\archive\handlers\DefaultArchiveHandler;
use sunvdong\archive\migrations\m261230_000001_add_archive_chunk_hashes;
use sunvdong\archive\models\DataArchive;
use sunvdong\archive\storage\OssStorage;
use yii\db\Query;

/** 仅在已初始化的隔离测试库中执行。 */
class ChunkTestHandler extends DefaultArchiveHandler
{
    public static $failAt = 1;

    public function beforeDelete(array $rows): void
    {
        if ((int)$rows[0]['id'] === self::$failAt) {
            throw new RuntimeException('simulated interruption');
        }
    }
}

(function () {
    $db = Yii::$app->db;
    $id = $db->driverName === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY';
    $db->createCommand("CREATE TABLE chunk_events (id $id, d DATE NOT NULL, note VARCHAR(100))")->execute();
    $db->createCommand('CREATE INDEX chunk_date_idx ON chunk_events(d, id)')->execute();
    $date = '2020-01-01';
    $rows = [];
    for ($i = 1; $i <= 2017; $i++) {
        $rows[] = [$i, $date, "摘要\n$i"];
    }
    $db->createCommand()->batchInsert('chunk_events', ['id', 'd', 'note'], $rows)->execute();
    $oss = new MultipartOss();
    // 每次重新实例化服务和驱动，只复用持久化对象与数据库。
    $run = function ($batch, $limit, $expected, $mode = 'crc64') use ($oss, $date) {
        $service = new DataArchiveService([
            'storage' => new OssStorage(['bucket' => 'private', 'prefix' => 'dev',
                'storageClass' => 'DeepColdArchive', 'client' => $oss, 'multipartThreshold' => 1]),
            'tasks' => ['chunks' => [
                'table' => 'chunk_events', 'timeColumn' => 'd', 'timeType' => 'date',
                'enabled' => true, 'verifyMode' => $mode, 'handler' => ChunkTestHandler::class,
                'batchSize' => $batch, 'maxDelete' => $limit,
            ]],
        ]);
        $success = $service->run('chunks', $date, true, function ($result) use (&$report) {
            $report = $result;
        });
        check(($report['error'] ?? $report['status']) === $expected && ($report['status'] !== 'error') === $success,
            "$mode chunk resume $expected (batch $batch, limit $limit)");
        return DataArchive::findOne(['archive_code' => 'chunks']);
    };
    $record = $run(257, 650, 'delete_batch');
    check($oss->completed === 1 && $oss->heads === 1 && !$oss->downloads,
        'multipart cold archive verified by HEAD before deletion');
    $original = $record->chunk_hashes;
    check(strlen($original) === 96 && (int)$record->deleted_count === 0 && $record->status === 'verified',
        'first batch rollback preserves all three original digests');
    expectFileFailure(function () use ($db) {
        (new m261230_000001_add_archive_chunk_hashes(['db' => $db, 'compact' => true]))->safeDown();
    }, 'migration refuses to discard active checkpoints');

    ChunkTestHandler::$failAt = 258;
    $record = $run(257, 650, 'delete_batch');
    $checkpoint = $record->chunk_hashes;
    $lines = explode("\n", gzdecode($oss->objects[$record->object_key]));
    $suffix = hash('sha256', implode("\n", array_slice($lines, 257, 743)) . "\n", true);
    check((int)$record->deleted_count === 257 && $checkpoint === $suffix . substr($original, 32),
        'second batch rollback preserves the first committed suffix');
    ChunkTestHandler::$failAt = 0;
    $sha256 = $record->sha256;
    foreach (['', str_repeat('0', 64)] as $invalid) {
        $record->updateAttributes(['sha256' => $invalid]);
        $run(200, 10, 'verify_object');
        check($record->refresh() && $record->chunk_hashes === $checkpoint
            && (int)$record->deleted_count === 257 && (int)(new Query())->from('chunk_events')->count() === 1760,
            'invalid file digest preserves the checkpoint and remaining rows');
    }
    $record->updateAttributes(['sha256' => $sha256]);
    $db->createCommand()->update('chunk_events', ['note' => 'changed'], ['id' => 2017])->execute();
    $run(200, 10, 'validate_source');
    $db->createCommand()->update('chunk_events', ['note' => "摘要\n2017"], ['id' => 2017])->execute();
    foreach ([null, substr($checkpoint, 1), substr($checkpoint, 0, 64) . str_repeat("\0", 32)] as $invalid) {
        $record->updateAttributes(['chunk_hashes' => $invalid]);
        $run(200, 10, 'validate_source');
    }
    $run(200, 10, 'validate_source', 'download');
    check($oss->downloads === 1 && $record->refresh() && (int)$record->deleted_count === 257,
        'download mode prechecks a corrupt last digest before any deletion');
    $record->updateAttributes(['chunk_hashes' => $checkpoint]);
    check((int)(new Query())->from('chunk_events')->count() === 1760,
        'bad checkpoint or changed final chunk blocks even a small first deletion');
    $record = $run(393, 393, 'partial');
    check((int)$record->deleted_count === 650, 'resume within a chunk after batch size change');
    $record = $run(1200, 700, 'partial');
    check((int)$record->deleted_count === 1350, 'limit crosses a chunk boundary');
    $record = $run(3000, 650, 'partial');
    check((int)$record->deleted_count === 2000, 'limit ends exactly on a chunk boundary');
    $record = $run(6, 100, 'complete');
    check($record->chunk_hashes === null && $record->sha256 === hash('sha256', $oss->objects[$record->object_key])
        && (int)$record->deleted_count === 2017 && !(new Query())->from('chunk_events')->exists(),
        'completion retains file metadata and releases binary digests');
    $run(1, 1, 'complete');
    check($oss->started === 1 && count($oss->objects) === 1 && $oss->downloads === 1 && $oss->heads === 11,
        'all CRC64 retries including a completed day use HEAD without downloading');
})();
