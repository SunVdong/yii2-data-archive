<?php

namespace sunvdong\archive\migrations;

use yii\db\Migration;

/**
 * 创建通用归档管理表。同一任务每天只有一条进度记录，不同任务可独立归档同一日期。
 * 清理开始后需保留本表，回滚删除会丢失文件定位、续跑进度和业务汇总冻结依据。
 */
class m261224_000001_create_data_archive extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%data_archive}}', [
            'id' => $this->bigPrimaryKey(),
            'archive_code' => $this->string(64)->notNull()->defaultValue(''),
            'table_name' => $this->string(64)->notNull()->defaultValue(''),
            'archive_date' => $this->date()->notNull(),
            'status' => $this->string(16)->notNull()->defaultValue('failed'),
            'bucket' => $this->string(128)->notNull()->defaultValue(''),
            'object_key' => $this->string(512)->notNull()->defaultValue(''),
            'record_count' => $this->bigInteger()->unsigned()->notNull()->defaultValue(0),
            'max_id' => $this->bigInteger()->unsigned()->notNull()->defaultValue(0),
            'sha256' => $this->string(64)->notNull()->defaultValue(''),
            'file_size' => $this->bigInteger()->unsigned()->notNull()->defaultValue(0),
            'deleted_count' => $this->bigInteger()->unsigned()->notNull()->defaultValue(0),
            'retry_count' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'last_error' => $this->string(500)->notNull()->defaultValue(''),
            'created_at' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'updated_at' => $this->integer()->unsigned()->notNull()->defaultValue(0),
        ], $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 ENGINE=InnoDB' : null);
        $this->createIndex('uk_data_archive_code_date', '{{%data_archive}}', ['archive_code', 'archive_date'], true);
    }

    public function safeDown()
    {
        $this->dropTable('{{%data_archive}}');
    }
}
