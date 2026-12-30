# Yii2 Data Archive

[English](README.md) · **简体中文**

将只追加的 MySQL 日志按自然日保存为 JSONL.gz。任务读回文件，验证大小、SHA-256 和源表内容，再分批删除。每批删除与进度更新在同一事务内提交，任务中断后可续跑。默认命令只预览。

## 适用范围

- PHP 7.2+，Yii 2.0.49.4+（2.x），生产使用 MySQL InnoDB 和 PDO MySQL。SQLite 仅供单进程隔离测试。
- 源表使用单列自增主键 `id`，时间列为秒级 Unix 时间戳（INT/BIGINT）或 DATE。需要时间列单列索引或以 `(时间列, id)` 开头的联合索引。
- 归档按表结构显式读取所有列，包括 MySQL 隐形列。列名须以字母或下划线开头，仅含字母、数字和下划线。归档账号需要所有列的读取权限，归档或续跑期间不要调整表结构。
- 只处理过期后不再修改或回填的表，字段须可无损编码为 UTF-8 JSON。先评估外键、级联删除、触发器、业务幂等和统计依赖，停用同表的其他清理任务。
- 整日归档需扫描源数据并在验证阶段锁定该日数据。按最大单日文件预留临时空间，至少容纳压缩文件及下载副本，评估锁等待和业务低峰时间。

## 安装

在应用的 `composer.json` 中添加 GitHub 仓库，保留已有的 Yii2 前端资产依赖来源，例如 Asset Packagist。

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/SunVdong/yii2-data-archive.git"
        }
    ]
}
```

使用 Composer 安装已发布的稳定版。请启用 `yiisoft/yii2-composer` 插件以注册扩展别名。

```sh
composer require sunvdong/yii2-data-archive

# 仅使用阿里云 OSS 时需要
composer require "aliyuncs/oss-sdk-php:^2.4.1"
```

将 `composer.json` 和 `composer.lock` 随应用提交，部署时执行 `composer install`。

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

在目标环境执行 `php yii migrate` 前先核对待执行列表。组件仅创建 `{{%data_archive}}`。若宿主已用本地迁移继承了组件迁移，省略 `migrationNamespaces` 注册，避免重复建表。

## 私有 OSS

替换上面的 `archiveStorage`。客户端由应用注入，也可在 `client` 中传入接受 Bucket 名称并返回 OssClient 的闭包，以便执行时校验业务环境。不要使用公开 CDN 桶。缺少桶名或前缀时执行失败，预览仍可查询数据库。

```php
'archiveStorage' => [
    'class' => \sunvdong\archive\storage\OssStorage::class,
    'bucket' => getenv('DATA_ARCHIVE_BUCKET') ?: '',
    'prefix' => getenv('DATA_ARCHIVE_PREFIX') ?: '',
    'client' => $ossClient,
],
```

为不同环境设置独立前缀。归档文件按月分目录，每天一份。文件名包含数据日期和压缩文件的 SHA-256 摘要。

```text
<prefix>/<task>/YYYY-MM/YYYY-MM-DD-<sha256>.jsonl.gz
```

需要查询对象是否存在、私有上传、读 ACL 和下载权限。执行前核验桶策略与实际访问权限。上传后会立即下载校验，存储类型必须支持即时读取。文件过期由 OSS 生命周期规则管理，例如按前缀保留 180 天。留足失败恢复时间，避免未清理完的归档先过期。

## 命令

默认只预览候选日期和行数，不上传文件、不删除记录，也不验证存储权限。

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
| `enabled` | 默认关闭，设为布尔值 `true` 后可执行 |
| `handler` | 可选。省略时优先使用该表绑定的处理器，未绑定的表使用 `DefaultArchiveHandler` |

## 业务扩展和恢复

可继承 [DefaultArchiveHandler](src/handlers/DefaultArchiveHandler.php) 或实现 [ArchiveHandlerInterface](src/contracts/ArchiveHandlerInterface.php)。

- `condition()` 返回稳定的 Yii 查询条件。清理、校验和归档共用该条件。
- `beforeArchive($date)` 在快照事务中执行，可生成日汇总。上传失败时会再次调用，写入必须幂等。
- `beforeDelete($rows)` 在每批删除事务中执行，使用同一数据库连接保存在线业务仍需的数据。失败抛出异常，由组件统一回滚。两个钩子均不要自行提交事务或调用外部写服务。
- 需要强制执行业务逻辑的表，在 `dataArchive.requiredHandlers` 配置 `表名 => 处理器类名`，任务中省略 `handler`。处理器的 `CODE` 常量必须等于任务标识。表名或标识不匹配、显式指定其他处理器时，组件拒绝执行。
- 依赖完整明细的其他命令可使用 `DataArchive::lockName($code, $date)` 与 `dataArchiveMutex` 协调，并检查归档状态。
- 新存储驱动实现 [ArchiveStorageInterface](src/contracts/ArchiveStorageInterface.php)。驱动负责禁止覆盖、访问限制及读写，任务统一检查下载副本。

按 `archive_code + archive_date` 查询管理记录。`failed` 可重新生成，`verified` 及 `partial` 必须复用原文件，`complete` 表示已清理完毕。出现校验错误时暂停该任务，核对原始文件、存储配置和剩余源记录，修复后重跑原命令。已有删除进度时不要清空管理表、回滚迁移或用残缺数据重建归档。组件不提供自动回灌命令。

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
