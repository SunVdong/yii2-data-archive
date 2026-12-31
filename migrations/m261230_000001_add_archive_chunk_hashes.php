<?php

namespace sunvdong\archive\migrations;

use yii\db\Migration;
use yii\db\Query;

class m261230_000001_add_archive_chunk_hashes extends Migration
{
    public function safeUp()
    {
        $table = '{{%data_archive}}';
        $this->addColumn($table, 'crc64', $this->string(20));
        $this->addColumn($table, 'chunk_size', $this->integer());
        $this->addColumn($table, 'chunk_hashes', $this->db->driverName === 'mysql' ? 'MEDIUMBLOB' : 'BLOB');
    }

    public function safeDown()
    {
        $table = '{{%data_archive}}';
        if ((new Query())->from($table)->where(['not', ['chunk_hashes' => null]])->exists($this->db)) {
            throw new \RuntimeException('请先完成依赖分块摘要的归档任务');
        }
        if ($this->db->driverName === 'sqlite') {
            throw new \RuntimeException('SQLite 测试库不支持通过 Yii 单独回滚分块迁移，请重建测试库');
        }
        $this->dropColumn($table, 'chunk_hashes');
        $this->dropColumn($table, 'chunk_size');
        $this->dropColumn($table, 'crc64');
    }
}
