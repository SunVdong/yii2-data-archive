<?php

use sunvdong\archive\DataArchiveService;
use sunvdong\archive\migrations\m261224_000001_create_data_archive;
use sunvdong\archive\migrations\m261230_000001_add_archive_chunk_hashes;
use sunvdong\archive\models\DataArchive;
use sunvdong\archive\storage\LocalStorage;
use yii\console\Application;
use yii\db\Connection;
use yii\helpers\FileHelper;
use yii\mutex\MysqlMutex;

// 仅在工作流的临时 MySQL 8 容器中运行。每次创建新表，不复用或清空已有表。
if (getenv('GITHUB_ACTIONS') !== 'true' || !getenv('ARCHIVE_CI_PASSWORD')) {
    throw new RuntimeException('Only run this test in the CI service container environment.');
}

require __DIR__ . '/files.php';
require dirname(__DIR__) . '/vendor/yiisoft/yii2/Yii.php';

$root = sys_get_temp_dir() . '/archive-mysql-' . bin2hex(random_bytes(12));
if (!mkdir($root, 0700)) {
    throw new RuntimeException('Temporary directory unavailable.');
}
try {
    new Application([
        'id' => 'archive-mysql',
        'basePath' => dirname(__DIR__),
        'timeZone' => 'UTC',
        'components' => [
            'db' => [
                'class' => Connection::class,
                'dsn' => 'mysql:host=127.0.0.1;port=33067;dbname=archive_ci;charset=utf8mb4',
                'username' => 'archive_ci',
                'password' => getenv('ARCHIVE_CI_PASSWORD'),
            ],
            'dataArchiveMutex' => ['class' => MysqlMutex::class, 'db' => 'db'],
            'archiveStorage' => ['class' => LocalStorage::class, 'directory' => $root],
        ],
    ]);
    $db = Yii::$app->db;
    (new m261224_000001_create_data_archive(['db' => $db]))->safeUp();
    (new m261230_000001_add_archive_chunk_hashes(['db' => $db]))->safeUp();
    $db->createCommand('CREATE TABLE events (
        id BIGINT AUTO_INCREMENT PRIMARY KEY, d DATE NOT NULL, extra VARCHAR(30) INVISIBLE, INDEX (d)
    ) ENGINE=InnoDB')->execute();
    $date = date('Y-m-d', strtotime('-31 days'));
    $db->createCommand()->insert('events', ['d' => $date, 'extra' => 'hidden-value'])->execute();
    $service = new DataArchiveService(['tasks' => [
        'events' => ['table' => 'events', 'timeColumn' => 'd', 'timeType' => 'date', 'enabled' => true],
    ]]);
    $service->task('events')->run($date, true);
    $record = DataArchive::findOne(['archive_code' => 'events', 'archive_date' => $date]);
    if (!$record || $record->status !== DataArchive::STATUS_COMPLETE
        || (int)$db->createCommand('SELECT COUNT(*) FROM events')->queryScalar() !== 0) {
        throw new RuntimeException('Unexpected MySQL archive state.');
    }
    $row = json_decode(gzdecode(file_get_contents($root . '/' . $record->object_key)), true);
    if (($row['extra'] ?? null) !== 'hidden-value') {
        throw new RuntimeException('Missing invisible column in the saved file.');
    }
    echo "PASS MySQL invisible column preserved\n";
    require __DIR__ . '/mysql-safety.php';
    require __DIR__ . '/chunks.php';
    (new m261230_000001_add_archive_chunk_hashes(['db' => $db]))->safeDown();
    if (isset($db->getTableSchema('data_archive', true)->columns['chunk_hashes'])) {
        throw new RuntimeException('Chunk migration rollback failed.');
    }
    echo "PASS MySQL chunk migration rollback\n";
} finally {
    FileHelper::removeDirectory($root);
}
