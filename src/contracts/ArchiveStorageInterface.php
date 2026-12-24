<?php

namespace sunvdong\archive\contracts;

/**
 * 存储驱动负责私有文件的安全读写。归档任务使用 ArchiveFile 压缩和校验文件，再根据核对结果更新删除进度。
 * 任何读写异常都应抛出，调用方会停止当前日期的清理。
 */
interface ArchiveStorageInterface
{
    /** 执行前验证存储位置和客户端。预览不调用此方法。 */
    public function checkConfig(): void;

    /** 返回稳定的存储位置标识，最多 128 字符，续跑时必须与管理表一致。 */
    public function getBucket(): string;

    /** 按内容键保存文件，禁止覆盖已有对象。返回包含环境前缀的完整对象键，最多 512 字符。 */
    public function upload(string $path, string $key): string;

    /** 将指定对象写入任务提供的临时文件。下载后由任务与原始压缩文件的摘要比对。 */
    public function download(string $key, string $path): void;
}
