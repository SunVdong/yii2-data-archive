# Yii2 Data Archive

[English](README.md) · **简体中文**

将只追加的 MySQL 日志按自然日保存为 JSONL.gz。默认下载校验大小和 SHA-256，OSS 也可选择 CRC64 校验并免下载续跑。两种模式都会逐行核对源表，再分批删除。每批删除与进度更新在同一事务内提交，任务中断后可续跑。默认命令只预览。

## 适用范围

- PHP 7.4+，Yii 2.0.56+（2.x），生产使用 MySQL InnoDB 和 PDO MySQL。SQLite 仅供单进程隔离测试。
- 在 Yii 的 `db` 连接中设置 `'charset' => 'utf8mb4'`。执行前会检查主库会话的 `character_set_client`、`character_set_connection` 和 `character_set_results`。任一值不是 `utf8mb4` 都会报 `mysql_utf8mb4_required`，避免四字节字符在读取时丢失。预览不做这项检查。
- 源表使用单列自增主键 `id`，时间列为秒级 Unix 时间戳（INT/BIGINT）或 DATE。需要时间列单列索引或以 `(时间列, id)` 开头的联合索引。
- 归档按表结构显式读取所有列，包括 MySQL 隐形列。列名须以字母或下划线开头，仅含字母、数字和下划线。归档账号需要所有列的读取权限，归档或续跑期间不要调整表结构。
- 只处理过期后不再修改或回填的表，字段须可无损编码为 UTF-8 JSON。先评估外键、级联删除、触发器、业务幂等和统计依赖，停用同表的其他清理任务。
- 整日归档需扫描源数据并在验证阶段锁定该日数据。按最大单日文件预留临时空间，至少容纳压缩文件及下载副本，评估锁等待和业务低峰时间。

## 安装

从 v0.1.2 升级前，请先检查 PHP 和 Yii 版本，并阅读[升级说明](CHANGELOG.md)。在应用根目录执行以下命令。保留 Yii2 前端资源的依赖来源（如 Asset Packagist），并启用 `yiisoft/yii2-composer` 插件以注册扩展别名。

```sh
composer require "sunvdong/yii2-data-archive:^0.2.0"

# 仅使用阿里云 OSS 时需要
composer require "aliyuncs/oss-sdk-php:^2.4.1"
```

随应用提交 `composer.json` 和 `composer.lock`，部署时执行 `composer install`。

## 配置控制台应用

将以下配置合并到控制台应用，保留原有的 `db` 和其他组件。示例先使用本地存储，在 Web 目录之外预先创建私有、持久、支持硬链接的目录。仅归档进程可写，避免目录中出现符号链接。多台机器使用共享存储并共用数据库锁。

```php
return [
    'timeZone' => 'Asia/Shanghai',
    'controllerMap' => [
        'data-archive' => \sunvdong\archive\commands\ArchiveController::class,
        'migrate' => [
            'class' => \yii\console\controllers\MigrateController::class,
            'migrationNamespaces' => ['sunvdong\archive\migrations'],
        ],
    ],
    'components' => [
        'dataArchiveMutex' => ['class' => \yii\mutex\MysqlMutex::class, 'db' => 'db'],
        'archiveStorage' => [
            'class' => \sunvdong\archive\storage\LocalStorage::class,
            'directory' => '/srv/private/archive',
        ],
        'dataArchive' => [
            'class' => \sunvdong\archive\DataArchiveService::class,
            'tasks' => [
                'access-log' => [
                    'table' => '{{%access_log}}',
                    'timeColumn' => 'created_at',
                    'keepDays' => 30,
                    'enabled' => true,
                ],
            ],
        ],
    ],
];
```

在目标环境执行 `php yii migrate` 前先核对待执行列表。首次安装按顺序执行建表迁移和[分块摘要迁移](migrations/m261230_000001_add_archive_chunk_hashes.php)。已有 `{{%data_archive}}` 的应用只需执行后者。若宿主通过本地迁移继承组件迁移，请沿用该方式为新增迁移创建子类，省略 `migrationNamespaces` 注册，避免重复建表。升级期间暂停任务，迁移后刷新表结构缓存再启用新版任务。缺少新列时，首次 CRC64 归档会报告 `chunk_migration_required`。

## 私有 OSS

替换上面的 `archiveStorage`。客户端由应用注入，也可在 `client` 中传入接受 Bucket 名称并返回 OssClient 的闭包，以便执行时校验业务环境。不要使用公开 CDN 桶。缺少桶名或前缀时执行失败，预览仍可查询数据库。

```php
'archiveStorage' => [
    'class' => \sunvdong\archive\storage\OssStorage::class,
    'bucket' => getenv('DATA_ARCHIVE_BUCKET') ?: '',
    'prefix' => getenv('DATA_ARCHIVE_PREFIX') ?: '',
    'storageClass' => '', // 留空沿用 Bucket 默认类型
    'multipartThreshold' => 100 * 1024 * 1024, // 可选，压缩后超过 100 MiB 自动分片
    'partSize' => 16 * 1024 * 1024, // 可选，每片默认 16 MiB
    'client' => $ossClient,
],
```

为不同环境设置独立前缀。归档文件按月分目录，每天一份。文件名包含数据日期和压缩文件的 SHA-256 摘要。

```text
<prefix>/<task>/YYYY-MM/YYYY-MM-DD-<sha256>.jsonl.gz
```

需要查询对象是否存在、私有上传、读 ACL 和下载权限。执行前核验桶策略与实际访问权限。文件过期由 OSS 生命周期规则管理，例如按前缀保留 180 天。留足失败恢复时间，避免未清理完的归档先过期。

### 自动分片上传

默认按**压缩后的文件大小**选择上传方式。不超过 100 MiB 时使用 [PutObject](https://help.aliyun.com/zh/oss/developer-reference/putobject)，超过时使用 [OSS 分片上传](https://help.aliyun.com/zh/oss/user-guide/multipart-upload)。合并后每天仍只有一个对象，按任务的 `verifyMode` 校验通过后才允许删除源记录。分片大小与数据库的 `batchSize`、`maxDelete` 和 SHA-256 摘要块无关。

- 两项配置均为整数字节数。`multipartThreshold` 范围为 1 字节至 5 GiB，`partSize` 范围为 100 KiB 至 5 GiB。处理大文件请使用 64 位 PHP。驱动按文件偏移逐片上传，必要时自动增大片长以控制在 10,000 片以内。若仍超限，报 `oss_upload_too_large`。
- 初始化时指定存储类型，[合并时](https://help.aliyun.com/zh/oss/developer-reference/completemultipartupload)设置私有 ACL。初始化和合并都请求禁止覆盖。开启或暂停版本控制的 Bucket 会忽略此防覆盖请求头，请隔离归档前缀的写权限。
- 在原有权限基础上授予归档前缀的 [`oss:AbortMultipartUpload`](https://help.aliyun.com/zh/oss/developer-reference/abortmultipartupload) 权限。临时故障时驱动最多额外重试当前片两次。OSS SDK 每次调用内部也可能重试。例如 SDK 2.7.3 在默认配置下连续收到 HTTP 500 时，每次调用最多发出五次请求。分片或合并失败时尝试取消本次上传，取消失败会报告 `oss_multipart_abort_failed`。建议配置 OSS 生命周期规则清理长期未完成的分片，清理间隔应长于最长上传时间。
- 进程退出后不保留上传 ID。重跑时，已有完整对象会重新校验，未合并的文件会从第一片重新上传。已登记快照的数据库删除断点仍按原规则续跑。

### 指定新对象的存储类型

在 `archiveStorage` 中设置 `storageClass`，例如 `'storageClass' => 'IA'`。省略或传空字符串时不发送 `x-oss-storage-class` 请求头。下表中的值区分大小写，其他值在执行前会被拒绝。可用类型取决于 Bucket 所在地域和 OSS 服务限制，详见 [PutObject](https://help.aliyun.com/zh/oss/developer-reference/putobject)。

| `storageClass` | 存储类型 | 需要下载对象正文时 |
| --- | --- | --- |
| `Standard` | 标准 | 可直接读取 |
| `IA` | 低频访问 | 可直接读取，可能产生取回费用 |
| `Archive` | 归档 | 开启[归档直读](https://help.aliyun.com/zh/oss/user-guide/archive-direct-reading/)或先解冻 |
| `ColdArchive` | 冷归档 | 先解冻 |
| `DeepColdArchive` | 深度冷归档 | 先解冻 |

显式指定 `ColdArchive` 或 `DeepColdArchive` 时，任务必须配置 `'verifyMode' => 'crc64'` 才能生成新快照。使用默认或显式的 `download` 时，执行命令会在生成快照前返回 `cold_storage_requires_crc64`，不会上传或删除。预览仍可查询行数。其他类型允许两种模式，留空时组件不推断桶的默认类型。

该设置只影响新上传的对象。重试时复用同名对象，修改配置不会转换其存储类型，也不会自动切换校验方式。

### 选择校验模式

在 `dataArchive.tasks` 的单个任务中设置 `'verifyMode' => 'crc64'`。省略时沿用 `download`。

| 模式 | 首次归档时如何校验 | 逐行核对使用的文件 |
| --- | --- | --- |
| `download` | 下载对象，比较压缩文件大小和 SHA-256，需要即时读取 | 下载副本 |
| `crc64` | 通过 [HeadObject](https://help.aliyun.com/zh/oss/developer-reference/headobject) 获取大小和服务端 CRC-64/XZ，与本地压缩文件比较，无需下载对象正文 | 再次核对 SHA-256 后的本地快照 |

`crc64` 需要 64 位 PHP 和支持该模式的存储驱动。OSS 会检查环境前缀、私有 ACL、`Content-Length` 和 `x-oss-hash-crc64ecma`，重试遇到同名对象也会重新检查。元数据缺失或不匹配时停止该日期的清理。CRC64 用于检查传输完整性，无法证明对象可下载。两种模式都保留 SHA-256、整日源数据复核和批次内逐行校验。

### CRC64 免下载续跑

新建的 CRC64 归档在 `data_archive` 保存整文件 `crc64`、每块行数 `chunk_size`（1000）和二进制 `chunk_hashes`。每块 SHA-256 覆盖按归档顺序排列的 JSONL 原文及换行符，占 32 字节。一天仍只有一个压缩对象。

- 续跑先核对原对象的私有权限、大小和 CRC64，再核对全部剩余行的分块摘要。即使本轮只删少量记录，任一剩余块不匹配也会阻止清理。无需保留临时文件或解冻对象。
- 若对有分块摘要的断点改用 `download`，会回读原件核对 SHA-256，并在本轮第一批删除前核对所有剩余块。
- 每批删除不跨摘要块。若 `batchSize` 或 `maxDelete` 使批次停在块内，任务从该块已核对的内容计算未删部分的摘要，与删除和进度同事务提交。下次可调整两个限额。完成时清空 `chunk_hashes`，保留整文件 SHA-256 和 CRC64。
- `download` 模式和没有分块信息的旧归档仍需下载原文件并核对 SHA-256。旧记录切换到 `crc64` 也不会从剩余数据补建摘要。下载可能产生取回费用，需要解冻时请先手动解冻。请勿在任务未完成时回滚迁移或混用新旧版本。

## 命令

省略执行选项或传 `--execute=0` 只预览候选日期和行数，不上传文件、不删除记录，也不验证存储权限。执行清理需显式传 `--execute=1`。裸 `--execute`、空值或 `true` 会返回参数错误。

```sh
# 预览所有已启用任务各自的首个候选日期
php yii data-archive/run

# 预览指定日期
php yii data-archive/run access-log --date=2026-01-01

# 会实际归档并删除源记录，仅在预览和恢复验证通过后执行
php yii data-archive/run access-log --date=2026-01-01 --execute=1
```

定时调度由宿主负责。省略任务和日期并传 `--execute=1` 会执行全部启用项。非零退出码代表至少一项失败。每次每个任务最多尝试 50 天，自动调度会交替处理积压与新日期。

| 配置 | 用法 |
| --- | --- |
| 任务标识 | 小写字母开头，允许小写字母、数字、短横线和下划线，最多 64 位。一个表只启用一个任务，启用后保持绑定稳定 |
| `table`、`timeColumn` | 必填，支持 Yii 表前缀 |
| `timeType` | 默认 `timestamp` 表示秒级整数，DATE 列指定 `date` |
| `keepDays` | 默认 30，保留今天和此前 30 个完整自然日，按控制台时区划分 |
| `batchSize` | 批量读取与单次删除的行数，默认及上限 3000 |
| `maxDelete` | 每次每任务的删除总量，默认及上限 100 万行。首次上传仍覆盖整日 |
| `verifyMode` | 默认 `download`，可选 `crc64`。本地存储仅支持 `download` |
| `enabled` | 默认关闭，设为布尔值 `true` 后可执行 |
| `handler` | 可选。省略时优先使用该表绑定的处理器，未绑定的表使用 `DefaultArchiveHandler` |

## 业务扩展和恢复

可继承 [DefaultArchiveHandler](src/handlers/DefaultArchiveHandler.php) 或实现 [ArchiveHandlerInterface](src/contracts/ArchiveHandlerInterface.php)。

- `condition()` 返回稳定的 Yii 查询条件。清理、校验和归档共用该条件。
- `beforeArchive($date)` 在快照事务中执行，可生成日汇总。上传失败时会再次调用，写入必须幂等。
- `beforeDelete($rows)` 在每批删除事务中执行，使用同一数据库连接保存在线业务仍需的数据。失败抛出异常，由组件统一回滚。两个钩子均不要自行提交事务或调用外部写服务。
- 需要强制执行业务逻辑的表，在 `dataArchive.requiredHandlers` 配置 `表名 => 处理器类名`，任务中省略 `handler`。处理器的 `CODE` 常量必须等于任务标识。表名或标识不匹配、显式指定其他处理器时，组件拒绝执行。
- 依赖完整明细的其他命令可使用 `DataArchive::lockName($code, $date)` 与 `dataArchiveMutex` 协调，并检查归档状态。
- 新存储驱动实现 [ArchiveStorageInterface](src/contracts/ArchiveStorageInterface.php)。如需支持 CRC64，实现其子接口 [Crc64StorageInterface](src/contracts/Crc64StorageInterface.php)，使用存储服务独立计算的校验值，校验失败时抛出异常。

按 `archive_code + archive_date` 查询管理记录。仅未登记快照且无删除进度的 `failed` 占位记录可重新生成。若出现 `invalid_archive_state`，请保留记录并核对原始文件和进度。`verified` 及 `partial` 必须复用原文件，`complete` 表示已清理完毕。

任务在主库上绕过查询缓存。每批检查新增主键范围并锁定复核待删行，最后一批提交前再次锁定检查当天是否还有符合条件的记录。并发回填可能导致当前批次回滚，已提交批次会保留。出现校验错误时暂停该任务，核对原始文件、存储配置和剩余源记录，修复后重跑原命令。已有删除进度时不要清空管理表、回滚迁移或用残缺数据重建归档。组件不提供自动回灌命令。

## 单独使用文件和存储类

[ArchiveFile](src/file/ArchiveFile.php)、[LocalStorage](src/storage/LocalStorage.php) 和 [OssStorage](src/storage/OssStorage.php) 可直接通过 Composer 自动加载，无需启动 Yii。完整归档任务仍依赖 Yii2 的查询、事务和互斥锁。直接创建本地驱动时传入实际目录，Yii 配置中的路径别名由 DataArchiveService 解析。

```php
use sunvdong\archive\file\ArchiveFile;

$file = new ArchiveFile();
try {
    $count = $file->write($rows); // 数组或逐行生成记录的迭代器
    $metadata = $file->metadata(); // 压缩文件的 sha256 和 file_size
    // 在清理临时文件前通过 $file->path() 将文件上传或复制到持久存储。
} finally {
    $file->remove();
}
```

直接调用驱动时先执行 `checkConfig()`。下载到另一份 ArchiveFile 后，用上传时保存的大小和摘要调用 `verify($size, $sha256)`，再通过 `batches($batchSize, $skip, $limit)` 读取每批 JSON 字符串。省略后两个参数会从头读到末尾。每次调用都会重新打开文件，跳过的行数以已提交进度为准。

## 开发验证

`php tests/files.php` 可单独验证文件处理和存储驱动，不加载 Yii。完整测试 `composer test` 已包含这组检查。

在包目录执行 `composer install`、`composer test`。测试使用 PDO SQLite 内存库、临时私有目录和内存 OSS 替身，覆盖预览、日期边界、分批续跑、文件和源数据变化、处理器回滚及权限错误。MySQL 行锁和真实存储权限需在各自的隔离环境验证。

[GitHub Actions](.github/workflows/ci.yml) 在 PHP 7.4、8.3 和 8.5 上执行依赖审计、语法检查和测试，并使用临时 MySQL 8.0 容器检查归档文件是否保留隐形列。

## 许可证

[MIT License](LICENSE) · Copyright (c) 2026 SunVdong
