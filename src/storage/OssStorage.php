<?php

namespace sunvdong\archive\storage;

use OSS\OssClient;
use sunvdong\archive\contracts\ArchiveStorageInterface;

/**
 * 管理私有 OSS 归档文件，供不同源表的任务共用。
 *
 * 以压缩文件的 SHA-256 命名对象，重试时复用已存在的对象。上传后由调用方发起认证下载，
 * 核对对象权限、文件大小和摘要，确认归档可读且内容一致后再进入数据库清理阶段。
 */
class OssStorage implements ArchiveStorageInterface
{
    /** @var string 私有归档 Bucket 名称，必须与公开 CDN 的 Bucket 分开。 */
    public $bucket = '';

    /** @var string 环境目录前缀，例如 data-archive/production。组件会自动追加任务标识、日期和文件名。 */
    public $prefix = '';

    /** @var OssClient|\Closure 宿主提供的客户端或返回客户端的工厂，预览时不连接 OSS。 */
    public $client;

    /** @var OssClient 本次执行通过宿主配置校验后取得的客户端，预览期间不初始化。 */
    private $resolvedClient;

    public function __construct(array $config = [])
    {
        $this->bucket = $config['bucket'] ?? '';
        $this->prefix = $config['prefix'] ?? '';
        $this->client = $config['client'] ?? null;
    }

    /**
     * 执行前检查目标位置，避免含用户标识的明细误传到公开 CDN 或混入其他环境的归档。
     * 此处只检查本地配置。部署时仍需核对 Bucket 的访问策略，下载校验时另行检查对象 ACL。
     */
    public function checkConfig(): void
    {
        if (!is_string($this->bucket) || !is_string($this->prefix) || strlen($this->bucket) > 128
            || trim($this->bucket) === '' || trim($this->bucket) !== $this->bucket
            || !preg_match('~^[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*$~D', trim($this->prefix, '/'))) {
            throw new \RuntimeException('必须配置私有归档 bucket 和环境前缀');
        }
        $this->resolvedClient = $this->client instanceof \Closure ? ($this->client)($this->bucket) : $this->client;
        if (!is_object($this->resolvedClient) || !class_exists(OssClient::class)) {
            throw new \RuntimeException('必须安装 OSS SDK 并配置客户端');
        }
    }

    public function getBucket(): string
    {
        return $this->bucket;
    }

    public function upload(string $path, string $key): string
    {
        $key = trim($this->prefix, '/') . '/' . $key;
        if (strlen($key) > 512) {
            throw new \RuntimeException('归档路径过长');
        }
        $client = $this->resolvedClient;
        if (!$client->doesObjectExist($this->bucket, $key)) {
            $client->uploadFile($this->bucket, $key, $path, [
                OssClient::OSS_HEADERS => [
                    OssClient::OSS_OBJECT_ACL => OssClient::OSS_ACL_TYPE_PRIVATE,
                    'x-oss-forbid-overwrite' => 'true',
                ],
            ]);
        }
        return $key;
    }

    public function download(string $key, string $path): void
    {
        if (strpos($key, trim($this->prefix, '/') . '/') !== 0
            || $this->resolvedClient->getObjectAcl($this->bucket, $key) !== OssClient::OSS_ACL_TYPE_PRIVATE) {
            throw new \RuntimeException('归档对象不在当前环境或权限不为 private');
        }
        $this->resolvedClient->getObject($this->bucket, $key, [OssClient::OSS_FILE_DOWNLOAD => $path]);
    }
}
