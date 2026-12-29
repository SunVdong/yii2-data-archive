<?php

namespace sunvdong\archive\storage;

use sunvdong\archive\contracts\ArchiveStorageInterface;

/**
 * 本地私有归档目录，适合离线验证或使用持久卷的单机任务。
 * 目录必须位于 Web 根目录之外，且仅归档进程可写。通过硬链接发布完整文件，避免覆盖已有归档。
 */
class LocalStorage implements ArchiveStorageInterface
{
    /** @var string 已存在的私有目录。由调用方解析路径别名。 */
    public $directory = '';

    public function __construct(array $config = [])
    {
        $this->directory = $config['directory'] ?? '';
    }

    public function checkConfig(): void
    {
        $root = !is_string($this->directory) || trim($this->directory) === ''
            ? false : realpath($this->directory);
        if (!$root || !is_dir($root) || !is_writable($root)) {
            throw new \RuntimeException('请配置可写的归档目录');
        }
        $this->directory = $root;
    }

    public function getBucket(): string
    {
        return 'local-' . hash('sha256', $this->directory);
    }

    public function upload(string $path, string $key): string
    {
        $target = $this->path($key);
        if (is_file($target)) {
            return $key;
        }
        $parent = dirname($target);
        if (!is_dir($parent) && !@mkdir($parent, 0700, true) && !is_dir($parent)) {
            throw new \RuntimeException('无法创建归档目录');
        }
        $temp = tempnam($parent, 'upload-');
        if ($temp === false) {
            throw new \RuntimeException('无法创建归档临时文件');
        }
        try {
            if (!copy($path, $temp) || (!@link($temp, $target) && !is_file($target))) {
                throw new \RuntimeException('无法保存本地归档');
            }
        } finally {
            @unlink($temp);
        }
        return $key;
    }

    public function download(string $key, string $path): void
    {
        $target = $this->path($key);
        if (!is_file($target) || !copy($target, $path)) {
            throw new \RuntimeException('无法读取本地归档');
        }
    }

    private function path(string $key): string
    {
        // 新文件按月分目录，续跑时还需读取旧的 YYYY/MM/DD/ 目录。
        if (!preg_match('~^[a-z][a-z0-9_-]{0,63}/(?:(\d{4}-\d{2})/\1-\d{2}-|\d{4}/\d{2}/\d{2}/)[a-f0-9]{64}\.jsonl\.gz$~D', $key)) {
            throw new \InvalidArgumentException('本地归档路径无效');
        }
        return $this->directory . DIRECTORY_SEPARATOR . $key;
    }
}
