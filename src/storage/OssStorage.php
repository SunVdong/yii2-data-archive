<?php

namespace sunvdong\archive\storage;

use OSS\Core\OssException;
use OSS\OssClient;
use sunvdong\archive\contracts\Crc64StorageInterface;

/**
 * 管理私有 OSS 归档文件，供不同源表的任务共用。
 *
 * 重试时复用已存在的对象。下载和读取校验元数据前均检查环境前缀及私有权限。
 */
class OssStorage implements Crc64StorageInterface
{
    private const MAX_PARTS = 10000;
    private const MAX_PART_BYTES = 5368709120;

    /** @var string 私有归档 Bucket 名称，必须与公开 CDN 的 Bucket 分开。 */
    public $bucket = '';

    /** @var string 环境目录前缀，例如 data-archive/production。组件会自动追加任务标识、日期和文件名。 */
    public $prefix = '';

    /** @var string 新对象的存储类型。空字符串表示不指定，沿用 Bucket 默认类型。 */
    public $storageClass = '';

    /** @var int 压缩文件超过此字节数才使用分片上传，默认 100 MiB。 */
    public $multipartThreshold = 104857600;

    /** @var int 默认每片 16 MiB，必要时自动增大以保持分片数不超过 10000。 */
    public $partSize = 16777216;

    /** @var OssClient|\Closure 宿主提供的客户端或返回客户端的工厂，预览时不连接 OSS。 */
    public $client;

    /** @var OssClient 本次执行通过宿主配置校验后取得的客户端，预览期间不初始化。 */
    private $resolvedClient;

    public function __construct(array $config = [])
    {
        $this->bucket = $config['bucket'] ?? '';
        $this->prefix = $config['prefix'] ?? '';
        $this->storageClass = array_key_exists('storageClass', $config) ? $config['storageClass'] : '';
        foreach (['multipartThreshold', 'partSize'] as $option) {
            if (array_key_exists($option, $config)) {
                $this->$option = $config[$option];
            }
        }
        $this->client = $config['client'] ?? null;
    }

    /**
     * 执行前检查目标位置，避免含用户标识的明细误传到公开 CDN 或混入其他环境的归档。
     * 此处只检查本地配置。部署时仍需核对 Bucket 的访问策略，校验时另行检查对象 ACL。
     */
    public function checkConfig(): void
    {
        if (!is_string($this->bucket) || !is_string($this->prefix) || strlen($this->bucket) > 128
            || trim($this->bucket) === '' || trim($this->bucket) !== $this->bucket
            || !preg_match('~^[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*$~D', trim($this->prefix, '/'))) {
            throw new \RuntimeException('必须配置私有归档 bucket 和环境前缀');
        }
        if (!in_array($this->storageClass, ['', 'Standard', 'IA', 'Archive', 'ColdArchive', 'DeepColdArchive'], true)) {
            throw new \RuntimeException('无效的 OSS 存储类型');
        }
        if (!is_int($this->multipartThreshold) || $this->multipartThreshold < 1
            || $this->multipartThreshold > self::MAX_PART_BYTES
            || !is_int($this->partSize) || $this->partSize < 102400 || $this->partSize > self::MAX_PART_BYTES) {
            throw new \RuntimeException('无效的 OSS 分片阈值或分片大小');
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

    /** 新上传的冷归档和深度冷归档对象无法立即下载。留空时不推断桶的默认类型。 */
    public function requiresCrc64ForUpload(): bool
    {
        return in_array($this->storageClass, ['ColdArchive', 'DeepColdArchive'], true);
    }

    public function upload(string $path, string $key): string
    {
        $key = trim($this->prefix, '/') . '/' . $key;
        if (strlen($key) > 512) {
            throw new \RuntimeException('归档路径过长');
        }
        $client = $this->resolvedClient;
        if (!$client->doesObjectExist($this->bucket, $key)) {
            clearstatcache(true, $path);
            $size = filesize($path);
            if ($size === false || $size < 0) {
                throw new \RuntimeException('无法确认 OSS 上传文件大小');
            }
            $headers = [
                OssClient::OSS_OBJECT_ACL => OssClient::OSS_ACL_TYPE_PRIVATE,
                'x-oss-forbid-overwrite' => 'true',
            ];
            if ($this->storageClass !== '') {
                $headers['x-oss-storage-class'] = $this->storageClass;
            }
            if ($size <= $this->multipartThreshold) {
                $client->uploadFile($this->bucket, $key, $path, [OssClient::OSS_HEADERS => $headers]);
            } else {
                $this->uploadMultipart($path, $key, $size, $headers);
            }
        }
        return $key;
    }

    /** SDK 的 multiuploadFile 不会把 ACL 和防覆盖请求头传给合并请求。 */
    private function uploadMultipart(string $path, string $key, int $size, array $headers): void
    {
        $partSize = max($this->partSize, intdiv($size - 1, self::MAX_PARTS) + 1);
        if ($partSize > self::MAX_PART_BYTES) {
            throw new OssUploadTooLargeException('归档文件超过 OSS 分片上传上限');
        }
        $client = $this->resolvedClient;
        $initHeaders = $headers;
        unset($initHeaders[OssClient::OSS_OBJECT_ACL]);
        $id = $client->initiateMultipartUpload($this->bucket, $key, [OssClient::OSS_HEADERS => $initHeaders]);
        if (!is_string($id) || $id === '') {
            throw new \RuntimeException('OSS 未返回分片上传 ID');
        }
        try {
            $parts = [];
            for ($offset = 0, $number = 1; $offset < $size; $offset += $length, $number++) {
                $length = min($partSize, $size - $offset);
                $etag = $this->uploadPart($key, $id, [
                    OssClient::OSS_FILE_UPLOAD => $path,
                    OssClient::OSS_PART_NUM => $number,
                    OssClient::OSS_SEEK_TO => $offset,
                    OssClient::OSS_LENGTH => $length,
                ]);
                $parts[] = ['PartNumber' => $number, 'ETag' => $etag];
            }
            unset($headers['x-oss-storage-class']);
            $client->completeMultipartUpload($this->bucket, $key, $id, $parts, [OssClient::OSS_HEADERS => $headers]);
        } catch (\Throwable $error) {
            try {
                $client->abortMultipartUpload($this->bucket, $key, $id);
            } catch (\Throwable $abortError) {
                // 合并成功后响应丢失时，上传 ID 也可能已经消失。重跑会重新检查同名对象。
                if (!$abortError instanceof OssException || $abortError->getErrorCode() !== 'NoSuchUpload') {
                    throw new OssAbortFailedException('OSS 分片上传失败且未能清理分片', 0, $error);
                }
            }
            throw $error;
        }
    }

    /** 对同一上传 ID 和片号重试临时故障，不重传已成功的片。 */
    private function uploadPart(string $key, string $id, array $options): string
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                $etag = $this->resolvedClient->uploadPart($this->bucket, $key, $id, $options);
                if (!is_string($etag) || trim($etag) === '') {
                    throw new \RuntimeException('OSS 未返回分片 ETag');
                }
                return $etag;
            } catch (OssException $error) {
                $status = (int)$error->getHTTPStatus();
                if ($attempt >= 2 || !in_array($status, [0, 408, 429, 500, 502, 503, 504], true)) {
                    throw $error;
                }
                usleep(100000 << $attempt);
            }
        }
    }

    public function download(string $key, string $path): void
    {
        $this->checkPrivateObject($key);
        $this->resolvedClient->getObject($this->bucket, $key, [OssClient::OSS_FILE_DOWNLOAD => $path]);
    }

    public function verifyCrc64(string $key, int $size, string $crc64): void
    {
        $this->checkPrivateObject($key);
        $headers = $this->resolvedClient->getObjectMeta($this->bucket, $key);
        $headers = is_array($headers) ? array_change_key_case($headers) : [];
        // CRC64 可能超过 PHP_INT_MAX，禁止转成整数或浮点数比较。
        if (($headers['content-length'] ?? null) !== (string)$size
            || ($headers['x-oss-hash-crc64ecma'] ?? null) !== $crc64) {
            throw new \RuntimeException('归档对象大小或 CRC64 校验失败');
        }
    }

    private function checkPrivateObject(string $key): void
    {
        if (strpos($key, trim($this->prefix, '/') . '/') !== 0
            || $this->resolvedClient->getObjectAcl($this->bucket, $key) !== OssClient::OSS_ACL_TYPE_PRIVATE) {
            throw new \RuntimeException('归档对象不在当前环境或权限不为 private');
        }
    }
}
