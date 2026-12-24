<?php

namespace sunvdong\archive\contracts;

/**
 * 归档流程的业务扩展接口。需要筛选记录、生成汇总或转存历史信息时，将实现类配置到任务的 handler。
 *
 * ArchiveTask 统一管理文件校验、事务和删除进度。业务处理失败时应抛出异常，
 * 让当前事务回滚，避免业务数据尚未保存就删除源记录。
 */
interface ArchiveHandlerInterface
{
    /**
     * 返回 Yii 查询条件，与服务计算的时间范围取交集。空数组表示归档目标日期的全部过期行。
     * 归档、续跑核对和删除共用该条件，避免依赖当前时间等会随重试变化的值。
     */
    public function condition(): array;

    /**
     * 在生成归档文件前，与读取明细共用同一数据库快照，适合计算整日汇总。
     * 上传失败后可能再次执行，写入应可重复。已校验归档的续跑会跳过此步骤。
     */
    public function beforeArchive(string $date): void;

    /**
     * 每批待删行与归档逐行核对后调用。使用同一数据库连接保存仍需在线使用的数据，
     * 让业务写入、明细删除和进度更新一起提交或回滚。不要在此提交事务或调用外部服务。
     *
     * @param array[] $rows 本批即将删除的完整源记录
     */
    public function beforeDelete(array $rows): void;
}
