<?php

namespace sunvdong\archive\models;

use yii\db\ActiveRecord;

/**
 * 按任务和自然日记录整日归档文件及分批清理进度。
 *
 * 文件校验通过后，重试必须复用原文件。每批删除与进度更新在同一事务内提交，
 * 续跑时可据此跳过已删除的记录，并核对归档中剩余的内容。
 *
 * @property int $id 主键
 * @property string $archive_code 归档配置中的任务标识
 * @property string $table_name 展开 Yii 表前缀后的源表名，续跑时用于核对任务绑定
 * @property string $archive_date 源记录所属自然日，格式为 Y-m-d
 * @property string $status 归档及清理状态，取值见 STATUS_* 常量
 * @property string $bucket 保存归档文件的存储位置标识
 * @property string $object_key 归档文件在存储桶内的完整对象键
 * @property int $record_count 归档文件包含的原始记录总数
 * @property int $max_id 归档记录的最大主键，用于检测归档后新增的记录
 * @property string $sha256 压缩文件的 SHA-256 摘要
 * @property string|null $crc64 压缩文件的无符号十进制 CRC-64/XZ
 * @property int|null $chunk_size 生成快照时的每块行数
 * @property string|null $chunk_hashes 按块号排列的二进制 SHA-256，清理完成后释放
 * @property int $file_size 压缩文件大小，单位为字节
 * @property int $deleted_count 已提交删除的累计行数
 * @property int $retry_count 自动调度记录的累计失败次数
 * @property string $last_error 最近一次自动调度失败的阶段标识，不保存原始异常内容
 * @property int $created_at 首次创建管理记录的 Unix 时间戳
 * @property int $updated_at 最近更新时间，也用于安排未完成日期的重试顺序
 */
class DataArchive extends ActiveRecord
{
    /** @var string 尚未确认有效归档，重试时可从完整明细重新生成文件。 */
    const STATUS_FAILED = 'failed';

    /** @var string 已确认整日归档，尚未提交第一批删除。 */
    const STATUS_VERIFIED = 'verified';

    /** @var string 部分批次已提交，需按 deleted_count 续跑。 */
    const STATUS_PARTIAL = 'partial';

    /** @var string 文件内的全部记录均已从源表清理。 */
    const STATUS_COMPLETE = 'complete';

    public static function tableName()
    {
        return '{{%data_archive}}';
    }

    /** 归档和依赖完整源数据的业务重算共用此锁，避免清理期间用残缺明细覆盖汇总。 */
    public static function lockName(string $code, string $date): string
    {
        return 'data-archive:' . $code . ':' . $date;
    }

    public function rules()
    {
        $rules = [
            [['archive_code', 'table_name', 'archive_date', 'status', 'bucket', 'record_count', 'max_id', 'file_size', 'updated_at'], 'required'],
            ['archive_date', 'date', 'format' => 'php:Y-m-d'],
            ['status', 'in', 'range' => [self::STATUS_FAILED, self::STATUS_VERIFIED, self::STATUS_PARTIAL, self::STATUS_COMPLETE]],
            [['record_count', 'max_id', 'file_size', 'deleted_count', 'retry_count', 'created_at', 'updated_at'], 'integer', 'min' => 0],
            [['deleted_count', 'retry_count', 'created_at'], 'default', 'value' => 0],
            [['object_key', 'sha256', 'last_error'], 'default', 'value' => ''],
            [['archive_code', 'table_name'], 'string', 'max' => 64],
            ['bucket', 'string', 'max' => 128],
            ['last_error', 'string', 'max' => 500],
            ['object_key', 'string', 'max' => 512],
            ['sha256', 'string', 'max' => 64],
        ];
        if ($this->hasAttribute('crc64')) {
            $rules[] = ['crc64', 'match', 'pattern' => '/^(0|[1-9][0-9]{0,19})$/D'];
        }
        if ($this->hasAttribute('chunk_size')) {
            $rules[] = ['chunk_size', 'integer', 'min' => 1];
        }
        return $rules;
    }
}
