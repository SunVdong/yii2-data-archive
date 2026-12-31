<?php

namespace sunvdong\archive\contracts;

/** 可在不下载对象的情况下，用存储服务计算的 CRC-64/XZ 校验压缩文件。 */
interface Crc64StorageInterface extends ArchiveStorageInterface
{
    /** 检查对象位置、访问权限、字节数和无符号十进制 CRC64。缺失或不匹配时抛出异常。 */
    public function verifyCrc64(string $key, int $size, string $crc64): void;
}
