<?php

namespace sunvdong\archive\file;

/**
 * 一份临时 JSONL.gz 文件，供生成快照或接收下载副本使用。调用方在 finally 中调用 remove()。
 * 文件内容按原始查询顺序读写，核对和续跑使用同一行编码，避免反序列化改变字段类型或精度。
 */
final class ArchiveFile
{
    /** @var string 仅指向本实例创建的临时文件，不能替换成存储中的归档原件。 */
    private $path;

    public function __construct()
    {
        $this->path = tempnam(sys_get_temp_dir(), 'data-archive-');
        if ($this->path === false) {
            throw new \RuntimeException('无法创建归档临时文件');
        }
    }

    /** 存储驱动通过此路径上传快照或写入下载副本。 */
    public function path(): string
    {
        return $this->path;
    }

    /** 生成单行 JSON，写入文件、计算整日指纹和删除前逐行比对共用此编码。 */
    public static function encodeRow(array $row): string
    {
        $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('归档记录编码失败');
        }
        return $json;
    }

    /** 流式写入查询结果，返回实际写入行数，供调用方与快照记录数核对。 */
    public function write(iterable $rows): int
    {
        $stream = gzopen($this->path, 'wb');
        if ($stream === false) {
            throw new \RuntimeException('无法打开归档临时文件');
        }
        $count = 0;
        try {
            foreach ($rows as $row) {
                $line = self::encodeRow($row) . "\n";
                if (gzwrite($stream, $line) !== strlen($line)) {
                    throw new \RuntimeException('归档写入失败');
                }
                $count++;
            }
        } finally {
            if (!gzclose($stream)) {
                throw new \RuntimeException('归档文件关闭失败');
            }
        }
        return $count;
    }

    /** @return array{sha256:string, file_size:int} 压缩后的文件摘要和字节数。 */
    public function metadata(): array
    {
        clearstatcache(true, $this->path);
        $size = filesize($this->path);
        $hash = hash_file('sha256', $this->path);
        if (!$size || $hash === false) {
            throw new \RuntimeException('归档文件校验失败');
        }
        return ['sha256' => $hash, 'file_size' => $size];
    }

    /** 流式计算压缩文件的 CRC-64/XZ，返回 OSS 使用的无符号十进制字符串。 */
    public function crc64(): string
    {
        if (PHP_INT_SIZE < 8) {
            throw new \RuntimeException('CRC64 校验需要 64 位 PHP');
        }
        // 反射多项式 0xC96C5795D7870F42。用按位取反避免超出有符号整数范围。
        $polynomial = ~0x3693A86A2878F0BD;
        $table = [];
        for ($i = 0; $i < 256; $i++) {
            $value = $i;
            for ($bit = 0; $bit < 8; $bit++) {
                $value = (($value >> 1) & PHP_INT_MAX) ^ (($value & 1) ? $polynomial : 0);
            }
            $table[] = $value;
        }

        $stream = fopen($this->path, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('无法打开归档文件');
        }
        $crc = -1;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || ($chunk === '' && !feof($stream))) {
                    throw new \RuntimeException('无法读取归档文件');
                }
                $length = strlen($chunk);
                for ($i = 0; $i < $length; $i++) {
                    $crc = $table[($crc ^ ord($chunk[$i])) & 0xff] ^ (($crc >> 8) & 0x00ffffffffffffff);
                }
            }
            return sprintf('%u', ~$crc);
        } finally {
            fclose($stream);
        }
    }

    /** 下载副本或本地快照必须和上传前的压缩文件完全一致，包含续跑时已处理的部分。 */
    public function verify(int $size, string $sha256): void
    {
        $actual = $this->metadata();
        if ($actual['file_size'] !== $size || $actual['sha256'] !== $sha256) {
            throw new \RuntimeException('归档文件大小或 SHA-256 校验失败');
        }
    }

    /**
     * 每次从头读取，跳过已提交的行。整日核对时读到文件末尾，删除时只读本轮限额。
     * 指定限额时必须读足对应行数，避免将截断文件当作正常结束。
     *
     * @return \Generator<int, string[]> 每批不含行尾换行符的 JSON 字符串
     */
    public function batches(int $batchSize, int $skip = 0, ?int $limit = null): \Generator
    {
        if ($batchSize < 1 || $skip < 0 || ($limit !== null && $limit < 0)) {
            throw new \InvalidArgumentException('归档读取范围无效');
        }
        $stream = gzopen($this->path, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('无法读取归档');
        }
        try {
            for ($i = 0; $i < $skip; $i++) {
                if (gzgets($stream) === false) {
                    throw new \RuntimeException('归档进度无效');
                }
            }
            $batch = [];
            $read = 0;
            while ($limit === null || $read < $limit) {
                $line = gzgets($stream);
                if ($line === false) {
                    if ($limit !== null || !gzeof($stream)) {
                        throw new \RuntimeException('归档记录不足');
                    }
                    break;
                }
                $batch[] = rtrim($line, "\r\n");
                $read++;
                if (count($batch) === $batchSize) {
                    yield $batch;
                    $batch = [];
                }
            }
            if ($batch !== []) {
                yield $batch;
            }
        } finally {
            gzclose($stream);
        }
    }

    public function remove(): void
    {
        @unlink($this->path);
    }
}
