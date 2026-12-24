<?php

namespace sunvdong\archive\handlers;

use sunvdong\archive\contracts\ArchiveHandlerInterface;

/**
 * 适用于过期后可直接归档、无需额外业务处理的追加日志表。任务省略 handler 时自动使用。
 *
 * 空条件让通用流程处理目标日期内的全部记录。若需保留部分行或在删除前转存数据，
 * 可继承此类，仅重写对应的接口方法。
 */
class DefaultArchiveHandler implements ArchiveHandlerInterface
{
    public function condition(): array
    {
        return [];
    }

    public function beforeArchive(string $date): void
    {
    }

    public function beforeDelete(array $rows): void
    {
    }
}
