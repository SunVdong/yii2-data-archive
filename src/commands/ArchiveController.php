<?php

namespace sunvdong\archive\commands;

use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * 数据归档命令入口。手动运行默认只预览，定时任务显式传入 --execute=1 执行清理。
 *
 * 预览全部启用任务：php yii data-archive/run
 * 指定任务和日期：php yii data-archive/run access-log --date=2026-10-01
 * 确认后在同一命令末尾加 --execute=1。任一任务失败时返回非零退出码，供调度端识别。
 */
class ArchiveController extends Controller
{
    /** @var string 指定已过保留期的自然日（Y-m-d）。留空时自动选取日期，预览仅显示每个任务的首个候选日。 */
    public $date = '';

    /** @var string|int|null 保持 null 让 Yii 保留裸 --execute 的布尔类型，避免被转换为字符串 1。 */
    public $execute;

    /** @var string 成功和预览结果的 Yii 日志分类。 */
    public $infoCategory = 'data-archive';

    /** @var string 失败阶段的 Yii 日志分类，便于宿主单独配置告警。 */
    public $errorCategory = 'data-archive';

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), ['date', 'execute']);
    }

    public function actionRun($code = '')
    {
        if (!in_array($this->execute, [null, '0', '1', 0, 1], true)
            || ($code !== '' && !preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $code))
            || ($this->date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $this->date))) {
            echo "invalid archive arguments\n";
            return ExitCode::USAGE;
        }
        $success = Yii::$app->get('dataArchive')->run($code, $this->date, (string)$this->execute === '1', function ($result) {
            $message = 'task=' . $result['code'] . ' date=' . $result['date']
                . ' archive=' . $result['status'] . ' count=' . $result['count'];
            if (isset($result['error'])) {
                $message .= ' error=' . $result['error'];
                Yii::error($message, $this->errorCategory);
            } else {
                Yii::info($message, $this->infoCategory);
            }
            echo $message . "\n";
        });
        return $success ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }
}
