<?php

namespace Doctrine\Helper\Driver;

use Doctrine\DBAL\Connection;

class Sqlite extends Driver
{
    public function getTableList(): array
    {
        $sql = <<<EOF
SELECT name FROM sqlite_master
WHERE type = 'table'
AND name != 'sqlite_sequence'
AND name != 'geometry_columns'
AND name != 'spatial_ref_sys'
UNION ALL SELECT name FROM sqlite_temp_master
WHERE type = 'table' ORDER BY name
EOF;
        $rs = $this->connection->fetchAllAssociative($sql);
        return array_column($rs, 'name');
    }

    public function getTableInfo(string $tableName = "")
    {
        return $this->connection->fetchAllAssociative("PRAGMA table_info('{$tableName}')");
    }

    public function makeIndexes(): string
    {
        $rs = $this->connection->fetchAllAssociative("PRAGMA index_list('{$this->tableName}')");
        $indexes = [];
        foreach ($rs as $item) {
            // 主键索引由 #[ORM\Id] 表达，不重复生成；partial 索引无法用 ORM 属性表达
            if (($item['origin'] ?? '') === 'pk' || !empty($item['partial'])) {
                continue;
            }
            $columns = array_column($this->connection->fetchAllAssociative("PRAGMA index_info('{$item['name']}')"), 'name');
            // 表达式索引的列名是 null，ORM 属性无法表达
            $columns = array_filter($columns, static fn ($v) => $v !== null && $v !== '');
            if (empty($columns)) {
                continue;
            }
            $class = empty($item['unique']) ? 'ORM\Index' : 'ORM\UniqueConstraint';
            $columnList = implode(', ', array_map(fn ($v) => $this->export($v), $columns));
            $indexes[] = "#[{$class}(name: " . $this->export($item['name']) . ", columns: [{$columnList}])]";
        }
        if (empty($indexes)) {
            return "";
        }
        return PHP_EOL . implode(PHP_EOL, $indexes);
    }

    public function getCreateSQL(): string
    {
        $rs = $this->connection->fetchAllAssociative("SELECT * FROM sqlite_master where type = 'table' and name = '{$this->tableName}'");
        return $rs[0]['sql'];
    }

    public function makeProperties(): array
    {
        $createSQL = $this->getCreateSQL();
        $properties = "";
        $getSet = "";
        $primaryArray = array_filter($this->tableInfo, function ($v) {
            // 复合主键时 pk 是列在主键里的顺序（1 开始），不是布尔值
            return (int) $v['pk'] > 0;
        });
        $primaryCount = count($primaryArray);
        $othersArray = array_filter($this->tableInfo, function ($v) {
            return (int) $v['pk'] === 0;
        });
        $this->tableInfo = [];
        array_push($this->tableInfo, ...$primaryArray, ...$othersArray);
        // 视图没有主键，Doctrine 会直接拒绝加载，这里给第一列挂一个占位主键
        $this->isView = $this->isViewTable();
        $this->syntheticIdColumn = null;
        if ($primaryCount === 0 && count($this->tableInfo) > 0 && $this->isView) {
            $this->syntheticIdColumn = (string) $this->tableInfo[0]['name'];
        }
        foreach ($this->tableInfo as $item) {
            [$type, $numOption] = $this->getTypeOption($item['type']);
            $columnName = $item['name'];
            if ($this->ucfirst === 'true') {
                $columnName = $this->upper($columnName);
            }
            $isPrimaryKey = ((int) $item['pk'] > 0);
            $isNullable = $item['notnull'];
            // INTEGER PRIMARY KEY 列的 notnull 是 0，但主键语义上非空
            if ($isPrimaryKey) {
                $isNullable = "1";
            }
            $columnDefault = $item['dflt_value'];
            $isAutoIncrement = $this->isAutoIncrement($createSQL, $item['name']);
            $nullable = "";
            $nullableType = "";
            if ($isNullable == "0") {
                $nullable = "nullable: true";
                $nullableType = "?";
            }
            $varType = match ($type) {
                "bigint", "decimal", "varchar", "nvarchar", "text", "clob", "blob" => "string",
                "smallint", "tinyint", "mediumint" ,"int" , "integer" => "int",
                "double", "float", "real", "double precision" => "float",
                "date", "datetime" => "\DateTimeInterface",
                "boolean" => 'bool',
                default => $type,
            };
            $ormColumnParam = [];
            if ($this->ucfirst === 'true') {
$ormColumnParam[] = "name: " . $this->export($item['name']);
            }
            if(in_array($type, ["int", "integer", "smallint", "mediumint", "bigint", "real", "float", "double", "double precision", "decimal",
                "varchar", "nvarchar", "blob", "clob", "text", "date", "datetime", "boolean"])){
                if ($type === 'smallint') {
                    $ormColumnParam[] = "type: Types::SMALLINT";
                } else if ($type === 'bigint') {
                    $ormColumnParam[] = "type: Types::BIGINT";
                } else if ($type === 'decimal') {
                    $ormColumnParam[] = "type: Types::DECIMAL";
                    $ormColumnParam[] = "precision: 10";
                    $ormColumnParam[] = "scale: 0";
                }else if ($type === 'blob') {
                    $ormColumnParam[] = "type: Types::BLOB";
                } else if ($type === 'text' || $type === 'clob') {
                    $ormColumnParam[] = "type: Types::TEXT";
                }else if($type === 'date'){
                    $ormColumnParam[] = "type: Types::DATE_MUTABLE";
                }else if ($type === 'datetime') {
                    $ormColumnParam[] = "type: Types::DATETIME_MUTABLE";
                }
                if (in_array($type, ['nvarchar', 'varchar'])) {
                    $characterMaximumLength = $numOption;
                    $ormColumnParam[] = "length: {$characterMaximumLength}";
                }
                if (!empty($nullable)) {
                    $ormColumnParam[] = $nullable;
                }
                $isSyntheticId = ($this->syntheticIdColumn !== null && $item['name'] === $this->syntheticIdColumn);
                if ($isSyntheticId) {
                    $properties .= $this->syntheticIdComment();
                }
                if (empty($ormColumnParam)) {
                    $properties .= "    #[ORM\Column]" . PHP_EOL;
                } else {
                    $ormColumnParam = implode(', ', $ormColumnParam);
                    $properties .= "    #[ORM\Column({$ormColumnParam})]" . PHP_EOL;
                }
                if ($isPrimaryKey || $isSyntheticId) {
                    $properties .= "    #[ORM\Id]" . PHP_EOL;
                    // 复合主键不能带自动生成策略，只能由业务赋值
                    if ($primaryCount === 1) {
                        if ($isAutoIncrement) {
                            $strategy = "strategy: \"IDENTITY\"";
                        } else {
                            $strategy = "strategy: \"NONE\"";
                        }
                        $properties .= "    #[ORM\GeneratedValue({$strategy})]" . PHP_EOL;
                    }
                }
                if (isset($columnDefault) && in_array($type, ['date', 'datetime', 'text'])) {
                    $columnDefault = null;
                }
                if (isset($columnDefault)) {
                    $literal = is_numeric($columnDefault)
                        ? $this->export($columnDefault + 0)
                        : $this->export((string) $this->normalizeDefault($columnDefault));
                    $properties .= "    private ?{$varType} \${$columnName} = {$literal};" . PHP_EOL . PHP_EOL;
                } else {
                    $properties .= "    private ?{$varType} \${$columnName} = null;" . PHP_EOL . PHP_EOL;
                }
            }
            $functionName = $this->upperName($item['name']);
            if(in_array($type, ["int", "integer", "smallint", "mediumint", "bigint", "real", "float", "double", "double precision", "decimal",
                "varchar", "nvarchar", "blob", "clob", "text", "date", "datetime", "boolean"])){
                $getSet .= "    public function get{$functionName}(): ?{$varType}" . PHP_EOL;
                $getSet .= "    {" . PHP_EOL;
                $getSet .= "        return \$this->{$columnName};" . PHP_EOL;
                $getSet .= "    }" . PHP_EOL . PHP_EOL;
                if (!$isAutoIncrement) {
                    $getSet .= "    public function set{$functionName}({$nullableType}{$varType} \${$columnName}): static" . PHP_EOL;
                    $getSet .= "    {" . PHP_EOL;
                    $getSet .= "        \$this->{$columnName} = \${$columnName};" . PHP_EOL;
                    $getSet .= PHP_EOL;
                    $getSet .= "        return \$this;" . PHP_EOL;
                    $getSet .= "    }" . PHP_EOL . PHP_EOL;
                }
            }
        }
        return [rtrim($properties), rtrim($getSet)];
    }

    /**
     * PRAGMA table_info 的 dflt_value 是建表时的原始字面量，
     * 例如 'abc'、"abc"、1，这里去掉外层引号并还原转义后的引号
     */
    private function getTypeOption(string $type): array
    {
        $type = strtolower($type);
        $strType = $type;
        $options = 0;
        if(str_contains($type, "(")){
            $first = strpos($type, "(");
            $strType = substr($type, 0, $first);
            $options = str_replace([")"], "", substr($type, $first + 1));
        }
        return [$strType, $options];
    }

    private function isAutoIncrement(string $sql, string $name): bool
    {
        // SQLite 只支持 INTEGER PRIMARY KEY AUTOINCREMENT，DDL 可能是单行也可能多行，
        // 按整段 SQL 匹配“列名 → autoincrement”比按行号向前回溯可靠
        return (bool) preg_match(
            '/\b' . preg_quote($name, '/') . '\b[^,]*?autoincrement/i',
            $sql
        );
    }
}