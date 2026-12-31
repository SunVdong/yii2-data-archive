<?php

namespace sunvdong\archive;

use Yii;
use yii\db\Query;
use yii\db\Schema;

/**
 * 统一构造源表查询，让日期选择、文件生成、内容核对和删除使用相同的时间边界与分页顺序。
 *
 * 创建时检查主键、时间列和索引。默认只查询业务允许归档的行，计算整日指纹和加锁时
 * 使用完整日期范围，以覆盖可能参与业务汇总但需要留在原表的记录。
 */
class ArchiveSource
{
    /** @var string 已展开 Yii 表前缀的源表名，用于普通查询和 MySQL 锁定读取。 */
    private $table;

    /** @var string[] 从源表结构显式选取所有列，避免 SELECT * 遗漏 MySQL 的 INVISIBLE 列。 */
    private $columns;

    /** @var string 经表结构校验的时间列名，也是分页游标的首个排序字段。 */
    private $column;

    /** @var bool 为 true 时按秒级时间戳查询当天零点至次日零点的左闭右开区间，否则按 DATE 等值查询。 */
    private $timestamp;

    /** @var array 处理器返回的 Yii 查询条件，与日期范围取交集。空数组表示不额外筛选。 */
    private $condition;

    /** @var string 时间列索引名称，MySQL 锁定读取时指定该索引以限定扫描范围。 */
    private $index;

    public function __construct(string $table, string $column, string $type, array $condition)
    {
        $db = Yii::$app->db;
        $schema = $db->getTableSchema($table, true);
        if (!$schema || $schema->primaryKey !== ['id'] || !$schema->columns['id']->autoIncrement
            || !isset($schema->columns[$column]) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $column)
            || $column === 'id' || !in_array($type, ['date', 'timestamp'], true)) {
            throw new \InvalidArgumentException('归档表需自增主键 id 和有效时间字段');
        }
        $this->table = $table;
        $this->columns = $schema->getColumnNames();
        foreach ($this->columns as $name) {
            if (!preg_match('/^[\p{L}_][\p{L}\p{N}_]*$/uD', $name)) {
                throw new \InvalidArgumentException('归档列名不支持特殊字符或数字开头');
            }
        }
        $this->column = $column;
        $this->timestamp = $type === 'timestamp';
        $this->condition = $condition;
        $types = $this->timestamp ? [Schema::TYPE_INTEGER, Schema::TYPE_BIGINT] : [Schema::TYPE_DATE];
        if (!in_array($schema->columns[$column]->type, $types, true)) {
            throw new \InvalidArgumentException('归档时间类型与表结构不符');
        }
        if ($db->driverName === 'mysql') {
            $engine = $db->createCommand('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table',
                [':table' => $table])->queryScalar();
            if ($engine !== 'InnoDB') {
                throw new \InvalidArgumentException('归档源表需要 InnoDB');
            }
        }
        foreach ($db->schema->getTableIndexes($table, true) as $index) {
            if ($index->columnNames === [$column] || array_slice($index->columnNames, 0, 2) === [$column, 'id']) {
                $this->index = $index->name;
                return;
            }
        }
        throw new \InvalidArgumentException('缺少时间字段索引');
    }

    public function nextDate(string $cutoff, string $after): ?string
    {
        $query = (new Query())->from($this->table)->select($this->column)
            ->where(['<', $this->column, $this->value($cutoff)])
            ->andWhere($this->condition);
        if ($after !== '') {
            $query->andWhere(['>=', $this->column, $this->nextDay($after)]);
        }
        $value = $query->orderBy([$this->column => SORT_ASC])->limit(1)->scalar();
        if ($value === false) {
            return null;
        }
        $date = $this->timestamp ? date('Y-m-d', (int)$value) : $value;
        if (strtotime($date) === false || date('Y-m-d', strtotime($date)) !== $date || $date >= $cutoff || $date <= $after) {
            throw new \RuntimeException('无效归档日期');
        }
        return $date;
    }

    public function day(string $date, bool $all = false): Query
    {
        $query = (new Query())->select($this->columns)->from($this->table);
        if ($this->timestamp) {
            $query->where(['>=', $this->column, $this->value($date)])
                ->andWhere(['<', $this->column, $this->nextDay($date)]);
        } else {
            $query->where([$this->column => $date]);
        }
        return $all ? $query : $query->andWhere($this->condition);
    }

    public function page(string $date, array $cursor, int $limit, bool $all = false): Query
    {
        $query = $this->day($date, $all);
        if ($cursor !== []) {
            $next = ['>', 'id', $cursor['id']];
            if ($this->timestamp) {
                $next = ['or', ['>', $this->column, $cursor[$this->column]],
                    ['and', [$this->column => $cursor[$this->column]], $next]];
            }
            $query->andWhere($next);
        }
        return $query->orderBy([$this->column => SORT_ASC, 'id' => SORT_ASC])->limit($limit);
    }

    public function lockDatePage(string $date, array $cursor, int $limit): array
    {
        $query = $this->page($date, $cursor, $limit, true)->select([$this->column, 'id']);
        return $this->lockedRows($query);
    }

    /** 整日预检之前记录全表主键上界，避免在每批事务里重复扫描全部历史记录。 */
    public function latestId(): int
    {
        return (int)(new Query())->from($this->table)->max('id');
    }

    /** 只读检查本轮开始后新增的行。不能锁住主键末尾，否则会阻塞正常写入。 */
    public function hasNewRows(string $date, int $afterId): bool
    {
        $query = $this->day($date)->select('id')->andWhere(['>', 'id', $afterId])->limit(1);
        if (Yii::$app->db->driverName === 'mysql') {
            $table = Yii::$app->db->quoteTableName($this->table);
            $query->from(["{$table} FORCE INDEX (PRIMARY)"]);
        }
        return $query->scalar() !== false;
    }

    public function lockedRows(Query $query): array
    {
        $db = Yii::$app->db;
        if ($db->driverName !== 'mysql') {
            return $query->all($db);
        }
        $table = $db->quoteTableName($this->table);
        $index = $db->quoteColumnName($this->index);
        $command = $query->from(["{$table} FORCE INDEX ({$index})"])->createCommand($db);
        return $db->createCommand($command->sql . ' FOR UPDATE', $command->params)->queryAll();
    }

    private function value(string $date)
    {
        return $this->timestamp ? strtotime($date) : $date;
    }

    private function nextDay(string $date)
    {
        return $this->value(date('Y-m-d', strtotime($date . ' +1 day')));
    }
}
