<?php

use sunvdong\archive\file\ArchiveFile;
use sunvdong\archive\storage\LocalStorage;
use sunvdong\archive\storage\OssStorage;

require dirname(__DIR__) . '/vendor/autoload.php';

/** 用内存模拟私有 OSS，只接受禁止覆盖的上传。 */
class MemoryOss
{
    /** @var string[] 以对象键索引的原始 gzip 内容。 */
    public $objects = [];
    public $uploadHeaders = [];

    /** @var string 可切换成公开读权限，验证清理会被阻止。 */
    public $acl = 'private';

    public $downloads = 0;
    public $heads = 0;
    public $metadataOverride = [];

    public function doesObjectExist($bucket, $key)
    {
        return isset($this->objects[$key]);
    }

    public function uploadFile($bucket, $key, $path, $options)
    {
        if ($options['headers']['x-oss-object-acl'] !== 'private'
            || $options['headers']['x-oss-forbid-overwrite'] !== 'true'
            || isset($this->objects[$key])) {
            throw new RuntimeException('unsafe upload');
        }
        $this->uploadHeaders[$key] = $options['headers'];
        $this->objects[$key] = file_get_contents($path);
    }

    public function getObjectAcl($bucket, $key)
    {
        return $this->acl;
    }

    public function getObject($bucket, $key, $options)
    {
        $this->downloads++;
        file_put_contents($options['fileDownload'], $this->objects[$key]);
    }

    public function getObjectMeta($bucket, $key)
    {
        $this->heads++;
        $bytes = $this->objects[$key];
        // 独立按位计算，模拟服务端对已保存对象返回的 CRC-64/XZ。
        $crc = -1;
        foreach (str_split($bytes) as $byte) {
            $crc ^= ord($byte);
            for ($i = 0; $i < 8; $i++) {
                $crc = (($crc >> 1) & PHP_INT_MAX) ^ (($crc & 1) ? ~0x3693A86A2878F0BD : 0);
            }
        }
        return $this->metadataOverride + [
            'Content-Length' => (string)strlen($bytes),
            'X-Oss-Hash-Crc64ecma' => sprintf('%u', ~$crc),
        ];
    }
}

function check($ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    echo "PASS $label\n";
}

function expectFileFailure(callable $action, string $label): void
{
    try {
        $action();
    } catch (RuntimeException $exception) {
        echo "PASS $label\n";
        return;
    }
    throw new RuntimeException($label);
}

// 单独运行本文件时只需要 Composer 自动加载和 OSS SDK，无需启动 Yii 应用。
(function () {
    $source = new ArchiveFile();
    $copy = new ArchiveFile();
    try {
        if (PHP_INT_SIZE >= 8) {
            file_put_contents($copy->path(), '123456789');
            check($copy->crc64() === '11051210869376104954', 'CRC-64/XZ unsigned check vector');
            file_put_contents($copy->path(), str_repeat(implode('', array_map('chr', range(0, 255))), 4097));
            check($copy->crc64() === '13785547858600311968', 'CRC-64/XZ across binary chunks');
        }
        $rows = [
            ['id' => 1, 'note' => "中文/换行\n测试"],
            ['id' => 2, 'note' => null],
            ['id' => 3, 'note' => str_repeat('x', 16384)],
        ];
        check($source->write(new ArrayIterator($rows)) === 3, 'streamed JSONL row count');
        $batches = iterator_to_array($source->batches(2));
        check(array_map('count', $batches) === [2, 1]
            && $batches[0][0] === '{"id":1,"note":"中文/换行\n测试"}'
            && json_decode($batches[1][0], true) === $rows[2], 'JSONL encoding and long lines');
        check(iterator_to_array($source->batches(2, 1, 1)) === [['{"id":2,"note":null}']],
            'skip committed rows and stop at the limit');
        expectFileFailure(function () use ($source) {
            iterator_to_array($source->batches(1, 4));
        }, 'invalid resume offset rejected');
        expectFileFailure(function () use ($source) {
            iterator_to_array($source->batches(2, 2, 2));
        }, 'short read rejected');
        expectFileFailure(function () {
            ArchiveFile::encodeRow(['note' => "\xff"]);
        }, 'invalid UTF-8 rejected');

        $meta = $source->metadata();
        $local = new LocalStorage(['directory' => sys_get_temp_dir()]);
        $local->checkConfig();
        check($local->getBucket() === 'local-' . hash('sha256', realpath(sys_get_temp_dir())), 'local storage without Yii');
        $oss = new OssStorage(['bucket' => 'test-private', 'prefix' => 'test', 'client' => new MemoryOss()]);
        $oss->checkConfig();
        $key = $oss->upload($source->path(), 'access/2026/01/01/' . $meta['sha256'] . '.jsonl.gz');
        check(!array_key_exists('x-oss-storage-class', $oss->client->uploadHeaders[$key]),
            'omitted storage class keeps the bucket default');
        $config = ['bucket' => 'test-private', 'prefix' => 'test', 'client' => $oss->client];
        foreach (['', 'Standard', 'IA', 'Archive', 'ColdArchive', 'DeepColdArchive'] as $class) {
            $driver = new OssStorage(['storageClass' => $class] + $config);
            $driver->checkConfig();
            $object = $driver->upload($source->path(), 'class-' . $class . '.jsonl.gz');
            $headers = $oss->client->uploadHeaders[$object];
            check($class === '' ? !array_key_exists('x-oss-storage-class', $headers)
                : ($headers['x-oss-storage-class'] ?? null) === $class,
                'OSS upload storage class ' . ($class ?: 'bucket default'));
        }
        $oss->upload($source->path(), 'class-DeepColdArchive.jsonl.gz');
        check($oss->client->uploadHeaders['test/class-DeepColdArchive.jsonl.gz']['x-oss-storage-class'] === 'DeepColdArchive',
            'a new storage class does not replace an existing object');
        foreach (['ia', 'Archive ', 'Glacier', null, false, 0, []] as $invalid) {
            expectFileFailure(function () use ($config, $invalid) {
                (new OssStorage(['storageClass' => $invalid] + $config))->checkConfig();
            }, 'reject invalid storage class ' . json_encode($invalid));
        }
        if (PHP_INT_SIZE >= 8) {
            $oss->verifyCrc64($key, $meta['file_size'], $source->crc64());
            check($oss->client->downloads === 0 && $oss->client->heads === 1, 'OSS metadata verification without Yii');
            expectFileFailure(function () use ($oss, $key, $meta) {
                $oss->verifyCrc64('other/' . $key, $meta['file_size'], '0');
            }, 'wrong environment rejected before HEAD');
            check($oss->client->heads === 1, 'no metadata read outside prefix');
            $oss->client->metadataOverride = ['X-Oss-Hash-Crc64ecma' => '11051210869376104955'];
            expectFileFailure(function () use ($oss, $key, $meta) {
                $oss->verifyCrc64($key, $meta['file_size'], '11051210869376104954');
            }, 'adjacent unsigned CRC64 values remain distinct');
            $oss->client->metadataOverride = [];
        }
        $oss->download($key, $copy->path());
        $copy->verify($meta['file_size'], $meta['sha256']);
        check(iterator_to_array($copy->batches(2)) === $batches, 'OSS round trip without Yii');
        expectFileFailure(function () use ($copy, $meta) {
            $copy->verify($meta['file_size'] + 1, $meta['sha256']);
        }, 'size mismatch rejected');
        expectFileFailure(function () use ($copy, $meta) {
            $copy->verify($meta['file_size'], str_repeat('0', 64));
        }, 'checksum mismatch rejected');
    } finally {
        $source->remove();
        $copy->remove();
    }
    check(!file_exists($source->path()) && !file_exists($copy->path()), 'temporary copies removed');
    check(!class_exists('Yii', false) && !class_exists('yii\base\Component', false), 'no Yii bootstrap or Component');
})();

require __DIR__ . '/multipart.php';
