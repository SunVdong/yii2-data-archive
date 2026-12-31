<?php

namespace sunvdong\archive;

use sunvdong\archive\contracts\ArchiveHandlerInterface;
use sunvdong\archive\contracts\ArchiveStorageInterface;
use sunvdong\archive\handlers\DefaultArchiveHandler;
use sunvdong\archive\models\DataArchive;
use sunvdong\archive\storage\LocalStorage;
use Yii;
use yii\base\Component;
use yii\di\Instance;

/**
 * 数据归档的统一入口，注册为 Yii 的 dataArchive 组件。
 *
 * 从配置白名单中选择任务，校验源表与业务处理器的绑定，再为每个任务创建独立的 ArchiveTask。
 * run() 传入空任务标识时依次处理所有启用项。单个任务失败后继续处理其他任务，最终返回失败。
 */
class DataArchiveService extends Component
{
    /** @var array<string, array> 以任务标识为键的配置，未启用的任务不参与调度。 */
    public $tasks = [];

    /** @var ArchiveStorageInterface|string|array 所有任务共用的存储组件。默认使用 Yii 的 archiveStorage，测试时可注入替身。 */
    public $storage = 'archiveStorage';

    /**
     * @var array<string, class-string<ArchiveHandlerInterface>> 受保护的源表名到必选处理器类名的映射。
     * 处理器的 CODE 必须与任务标识一致。任务省略 handler 时自动使用绑定的类，显式配置必须一致。
     */
    public $requiredHandlers = [];

    public function run(string $code, string $date, bool $execute, callable $report): bool
    {
        if ($code !== '' && !isset($this->tasks[$code])) {
            $report(['code' => $code, 'date' => $date, 'status' => 'error', 'error' => 'unknown_task', 'count' => 0]);
            return false;
        }

        $success = true;
        foreach ($this->tasks as $name => $config) {
            if ($code !== '' && $code !== $name) {
                continue;
            }
            if ($code === '' && ($config['enabled'] ?? false) === false) {
                continue;
            }
            $failed = false;
            $emit = function (array $result) use ($name, $report, &$failed) {
                $failed = $failed || $result['status'] === 'error';
                $report(['code' => $name] + $result);
            };
            try {
                $task = $this->task($name);
                $results = $task->run($date, $execute, $config['maxDelete'] ?? ArchiveTask::MAX_DELETE,
                    $config['batchSize'] ?? ArchiveTask::MAX_BATCH_SIZE, $emit);
                if ($results === []) {
                    $emit(['date' => $date, 'status' => 'empty', 'count' => 0]);
                }
            } catch (\Throwable $exception) {
                if (!$failed) {
                    $emit(['date' => $date, 'status' => 'error', 'error' => 'task_failed', 'count' => 0]);
                }
                $failed = true;
            }
            $success = $success && !$failed;
        }
        return $success;
    }

    public function task(string $code): ArchiveTask
    {
        $config = $this->tasks[$code] ?? [];
        if (!preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $code) || ($config['enabled'] ?? false) !== true
            || !is_string($config['table'] ?? null) || !is_string($config['timeColumn'] ?? null)
            || array_diff(array_keys($config), ['table', 'timeColumn', 'timeType', 'keepDays', 'batchSize', 'maxDelete',
                'handler', 'enabled', 'verifyMode'])) {
            throw new \InvalidArgumentException('归档任务未启用或配置无效');
        }
        $schema = Yii::$app->db->schema;
        $table = $schema->getRawTableName($config['table']);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $table)
            || strcasecmp($table, $schema->getRawTableName(DataArchive::tableName())) === 0) {
            throw new \InvalidArgumentException('归档表名无效');
        }
        foreach ($this->tasks as $other => $definition) {
            if ($other !== $code && ($definition['enabled'] ?? false) === true
                && is_string($definition['table'] ?? null)
                && strcasecmp($schema->getRawTableName($definition['table']), $table) === 0) {
                throw new \InvalidArgumentException('同一数据表不能重复归档');
            }
        }
        foreach (['keepDays', 'maxDelete', 'batchSize'] as $key) {
            if (array_key_exists($key, $config) && (!is_int($config[$key]) || $config[$key] < 1)) {
                throw new \InvalidArgumentException('归档天数或批次配置无效');
            }
        }
        foreach ($this->requiredHandlers as $source => $required) {
            $matchesTable = strcasecmp($schema->getRawTableName($source), $table) === 0;
            // 未加载或缺少 CODE 的处理器只阻止绑定表。可识别的 CODE 仍禁止被其他表占用。
            try {
                $boundCode = is_string($required) && defined($required . '::CODE') ? $required::CODE : null;
            } catch (\Throwable $exception) {
                if ($matchesTable) {
                    throw $exception;
                }
                continue;
            }
            if (!$matchesTable && $code !== $boundCode) {
                continue;
            }
            if (!$matchesTable || $code !== $boundCode
                || (array_key_exists('handler', $config) && $config['handler'] !== $required)) {
                throw new \InvalidArgumentException('受保护的归档表与任务或处理器不匹配');
            }
            $config['handler'] = $required;
        }
        $handler = array_key_exists('handler', $config) ? $config['handler'] : DefaultArchiveHandler::class;
        if (!is_string($handler) || !is_subclass_of($handler, ArchiveHandlerInterface::class)) {
            throw new \InvalidArgumentException('归档处理器无效');
        }
        $storage = Instance::ensure($this->storage, ArchiveStorageInterface::class);
        if ($storage instanceof LocalStorage && is_string($storage->directory)) {
            $storage->directory = Yii::getAlias($storage->directory);
        }
        return new ArchiveTask([
            'code' => $code,
            'table' => $table,
            'timeColumn' => $config['timeColumn'],
            'timeType' => $config['timeType'] ?? 'timestamp',
            'keepDays' => $config['keepDays'] ?? 30,
            'verifyMode' => array_key_exists('verifyMode', $config) ? $config['verifyMode'] : ArchiveTask::VERIFY_DOWNLOAD,
            'handler' => Yii::createObject($handler),
            'storage' => $storage,
        ]);
    }
}
