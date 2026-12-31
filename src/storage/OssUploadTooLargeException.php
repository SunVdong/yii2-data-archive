<?php

namespace sunvdong\archive\storage;

/** 文件大小超过 OSS 分片数量和单片大小允许的上限。 */
final class OssUploadTooLargeException extends \RuntimeException
{
}
