<?php

namespace sunvdong\archive\file;

/** 每块覆盖原始 JSONL 行（含换行符），块号与整日文件一致，不随删除批次变化。 */
final class ArchiveChunks
{
    const ROWS = 1000;
    private const BYTES = 32;

    private $size;
    private $hashes;
    private $deleted;
    private $total;

    public static function fromFile(ArchiveFile $file, int $total): string
    {
        $hashes = '';
        $count = 0;
        foreach ($file->batches(self::ROWS) as $lines) {
            $count += count($lines);
            $hashes .= self::digest($lines);
        }
        if ($count !== $total || strlen($hashes) > 16777215) {
            throw new \RuntimeException('归档行数不符或分块摘要超过 MEDIUMBLOB 容量');
        }
        return $hashes;
    }

    public function __construct(array $archive)
    {
        $this->size = (int)$archive['chunk_size'];
        $this->hashes = $archive['chunk_hashes'];
        $this->deleted = (int)$archive['deleted_count'];
        $this->total = (int)$archive['record_count'];
        if ($this->size < 1 || $this->size > self::ROWS || !is_string($this->hashes)
            || strlen($this->hashes) !== (intdiv($this->total - 1, $this->size) + 1) * self::BYTES) {
            throw new \RuntimeException('归档分块摘要缺失或长度不符');
        }
    }

    private static function digest(array $lines): string
    {
        $hash = hash_init('sha256');
        foreach ($lines as $line) {
            hash_update($hash, $line . "\n");
        }
        return hash_final($hash, true);
    }

    /** 先核对全部剩余块，包括本轮限额以外的行。 */
    public function verify(iterable $source): void
    {
        // 耗尽生成器，逐块校验，不保留整日内容。
        iterator_count($this->checkedChunks($source));
    }

    /** 重新核对将要删除的块，生成供事务内逐行比对的原文和对应的进度变更。 */
    public function batches(iterable $source, int $batchSize, int $limit): \Generator
    {
        if ($batchSize < 1 || $limit < 1) {
            throw new \InvalidArgumentException('分块清理范围无效');
        }
        foreach ($this->checkedChunks($source) as $index => $lines) {
            while ($lines !== []) {
                $expected = array_splice($lines, 0, min($batchSize, $limit));
                $progress = [];
                if ($lines !== []) {
                    // 只从已验证的块计算尾部摘要，不能在删除后重新查询源表作为基准。
                    $this->hashes = substr_replace($this->hashes, self::digest($lines),
                        $index * self::BYTES, self::BYTES);
                    $progress['chunk_hashes'] = $this->hashes;
                }
                yield [$expected, $progress];
                $limit -= count($expected);
                if ($limit === 0) {
                    return;
                }
            }
        }
    }

    private function checkedChunks(iterable $source): \Generator
    {
        $position = $this->deleted;
        $lines = [];
        foreach ($source as $line) {
            $lines[] = $line;
            $position++;
            if ($position % $this->size === 0 || $position === $this->total) {
                $index = intdiv($position - 1, $this->size);
                if (self::digest($lines) !== substr($this->hashes, $index * self::BYTES, self::BYTES)) {
                    throw new \RuntimeException('剩余源数据与归档分块摘要不一致');
                }
                yield $index => $lines;
                $lines = [];
            }
        }
        if ($position !== $this->total) {
            throw new \RuntimeException('剩余源记录数不符');
        }
    }
}
