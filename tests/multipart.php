<?php

use OSS\Core\OssException;
use sunvdong\archive\file\ArchiveFile;
use sunvdong\archive\storage\OssStorage;
use sunvdong\archive\storage\OssUploadTooLargeException;

/** 模拟 OSS 按上传 ID 暂存分片，合并时才生成可读对象。 */
class MultipartOss extends MemoryOss
{
    public $started = 0;
    public $completed = 0;
    public $aborted = 0;
    public $calls = [];
    public $failComplete = false;
    public $race = false;
    public $failAbort = false;
    public $failOnce = 0;
    public $badEtag = false;
    public $sessions = [];

    public function initiateMultipartUpload($bucket, $key, $options)
    {
        if ($options['headers']['x-oss-forbid-overwrite'] !== 'true') {
            throw new RuntimeException('missing overwrite protection');
        }
        $id = 'upload-' . ++$this->started;
        $this->sessions[$id] = ['headers' => $options['headers'], 'parts' => [], 'tags' => []];
        return $id;
    }

    public function uploadPart($bucket, $key, $id, $options)
    {
        $number = $options['partNumber'];
        $this->calls[] = [$id, $number, $options['seekTo'], $options['length']];
        if ($this->failOnce === $number) {
            $this->failOnce = 0;
            throw new OssException(['status' => 503, 'code' => 'Busy', 'message' => 'retry', 'request-id' => 'test']);
        }
        if ($this->badEtag) {
            return '';
        }
        $part = file_get_contents($options['fileUpload'], false, null, $options['seekTo'], $options['length']);
        if (strlen($part) !== $options['length'] || $number !== count($this->sessions[$id]['parts']) + 1) {
            throw new RuntimeException('invalid range or sequence');
        }
        $etag = '"' . hash('sha256', $part) . '"';
        $this->sessions[$id]['parts'][] = $part;
        $this->sessions[$id]['tags'][] = ['PartNumber' => $number, 'ETag' => $etag];
        return $etag;
    }

    public function completeMultipartUpload($bucket, $key, $id, $parts, $options)
    {
        $session = $this->sessions[$id];
        if ($this->race) {
            $this->objects[$key] = 'concurrent upload';
        }
        if ($this->failComplete || isset($this->objects[$key]) || $session['tags'] !== $parts
            || $options['headers']['x-oss-object-acl'] !== 'private'
            || $options['headers']['x-oss-forbid-overwrite'] !== 'true'
            || isset($options['headers']['x-oss-storage-class'])) {
            throw new RuntimeException('failed merge');
        }
        $this->uploadHeaders[$key] = $session['headers'] + $options['headers'];
        $this->objects[$key] = implode('', $session['parts']);
        unset($this->sessions[$id]);
        $this->completed++;
    }

    public function abortMultipartUpload($bucket, $key, $id)
    {
        if ($this->failAbort) {
            throw new RuntimeException('abort failed');
        }
        unset($this->sessions[$id]);
        $this->aborted++;
    }
}

(function () {
    $client = new MultipartOss();
    $config = ['bucket' => 'private', 'prefix' => 'dev', 'client' => $client];
    foreach (['multipartThreshold' => [0, -1, '100', null, 5368709121],
        'partSize' => [102399, 1.5, false, null, 5368709121]] as $name => $values) {
        foreach ($values as $value) {
            expectFileFailure(function () use ($config, $name, $value) {
                (new OssStorage($config + [$name => $value]))->checkConfig();
            }, 'reject invalid ' . $name . ' ' . json_encode($value));
        }
    }
    $file = new ArchiveFile();
    try {
        $path = $file->path();
        $config += ['multipartThreshold' => 204800, 'partSize' => 102400];
        $driver = new OssStorage($config);
        $driver->checkConfig();
        $bytes = str_repeat('a', 102400) . str_repeat('b', 102400);
        file_put_contents($path, $bytes);
        $key = $driver->upload($path, 'exact');
        check($client->started === 0 && $client->objects[$key] === $bytes, 'threshold inclusive for simple upload');
        file_put_contents($path, '!', FILE_APPEND);
        $client->failOnce = 2;
        $key = $driver->upload($path, 'large');
        check($client->calls === [
            ['upload-1', 1, 0, 102400], ['upload-1', 2, 102400, 102400],
            ['upload-1', 2, 102400, 102400], ['upload-1', 3, 204800, 1],
        ] && $client->objects[$key] === $bytes . '!' && !$client->sessions,
            'retry only the interrupted part and merge a one-byte tail');
        $driver->upload($path, 'large');
        check($client->started === 1 && $client->completed === 1, 'existing object skips multipart upload');
        foreach (['', 'Standard', 'IA', 'Archive', 'ColdArchive', 'DeepColdArchive'] as $class) {
            $driver = new OssStorage($config + ['storageClass' => $class]);
            $driver->checkConfig();
            $key = $driver->upload($path, 'storage-' . $class);
            check(($client->uploadHeaders[$key]['x-oss-storage-class'] ?? '') === $class,
                'multipart initialization honors ' . ($class ?: 'bucket default'));
        }
        $client->badEtag = true;
        expectFileFailure(function () use ($driver, $path) {
            $driver->upload($path, 'bad-etag');
        }, 'empty ETag fails upload');
        check($client->aborted === 1 && !$client->sessions && !isset($client->objects['dev/bad-etag']),
            'empty ETag aborts the correct session');
        $client->badEtag = false;
        $client->race = true;
        expectFileFailure(function () use ($driver, $path) {
            $driver->upload($path, 'race');
        }, 'concurrent object creation blocks merge');
        check($client->aborted === 2 && !$client->sessions && $client->objects['dev/race'] === 'concurrent upload',
            'abort leaves concurrent object intact');
    } finally {
        $file->remove();
    }
})();

/** 只模拟文件大小，检查大文件的首片规划，无需创建实际大文件。 */
class ArchiveSizeStream
{
    public $context;

    public function url_stat($path, $flags)
    {
        return ['size' => (int)substr($path, strlen('archivesize://'))];
    }
}

if (PHP_INT_SIZE >= 8 && stream_wrapper_register('archivesize', ArchiveSizeStream::class)) {
    try {
        $client = new MultipartOss();
        $client->badEtag = true;
        $driver = new OssStorage(['bucket' => 'private', 'prefix' => 'dev', 'client' => $client]);
        $driver->checkConfig();
        check($driver->multipartThreshold === 104857600, 'default multipart threshold is 100 MiB');
        foreach ([5368709121 => 16777216, 167772160001 => 16777217, 53687091200000 => 5368709120] as $size => $part) {
            expectFileFailure(function () use ($driver, $size) {
                $driver->upload('archivesize://' . $size, 'simulated');
            }, 'stop simulated large upload at first ETag');
            check(end($client->calls)[3] === $part, 'part size for ' . $size . ' bytes');
        }
        try {
            $driver->upload('archivesize://53687091200001', 'over-limit');
            throw new RuntimeException('expected multipart size limit');
        } catch (OssUploadTooLargeException $error) {
            check($client->started === 3, 'oversized object rejected before initiating upload');
        }
    } finally {
        stream_wrapper_unregister('archivesize');
    }
}
