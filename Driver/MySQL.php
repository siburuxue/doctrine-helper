<?php

namespace Doctrine\Helper\Driver;

use Doctrine\DBAL\Connection;

class MySQL extends Driver
{
    public function getTableList(): array
    {
        $rs = $this->connection->fetchAllAssociative("show tables");
        return array_column($rs, 'Tables_in_' . $this->database);
    }

    public function getTableInfo(string $tableName = ""): array
    {
        $sql = "select * from information_schema.columns where table_name='{$tableName}' and TABLE_SCHEMA = '{$this->database}' order by ORDINAL_POSITION";
        return $this->connection->fetchAllAssociative($sql);
    }

    public function isViewTable(string $tableName = ''): bool
    {
        $name = $tableName !== '' ? $tableName : $this->tableName;
        $sql = "select 1 from information_schema.views where table_schema = '{$this->database}' and table_name = '{$name}'";

        return (bool) $this->connection->fetchOne($sql);
    }

    public function makeIndexes(): string
    {
        $sql = "show index from `{$this->tableName}` from {$this->database} where key_name <> 'PRIMARY'";
        $rs = $this->connection->fetchAllAssociative($sql);
        if (empty($rs)) {
            return "";
        }
        $indexes = [];
        $indexArray = [];
        foreach ($rs as $r) {
            if (isset($indexArray[$r['Key_name']])) {
                $indexArray[$r['Key_name']]['Column_name'][] = $r['Column_name'];
            } else {
                $indexArray[$r['Key_name']] = [
                    'Non_unique' => $r['Non_unique'],
                    'Column_name' => [$r['Column_name']]
                ];
            }
        }
        foreach ($indexArray as $key => $item) {
            $class = "ORM\Index";
            if ($item['Non_unique'] == '0') {
                $class = "ORM\UniqueConstraint";
            }
            $columns = implode(', ', array_map(fn ($v) => $this->export($v), $item['Column_name']));
            $tmp = "#[{$class}(name: " . $this->export($key) . ", columns: [{$columns}])]";
            $indexes[] = $tmp;
        }
        return PHP_EOL . implode(PHP_EOL, $indexes);
    }

    /**
     * Doctrine 没有对应类型的那些，用 columnDefinition 原样保留数据库里的定义。
     */
    private const LOSSLESS_TYPES = ['year', 'tinyint', 'mediumint', 'float', 'binary', 'bit', 'enum', 'set'];

    private function needColumnDefinition(string $type, string $columnType): bool
    {
        return in_array($type, self::LOSSLESS_TYPES, true)
            || preg_match('/\b(unsigned|zerofill)\b/i', $columnType) === 1;
    }

    /**
     * 拼出完整的列定义：columnDefinition 会整体覆盖 Doctrine 的声明，
     * 所以 NOT NULL、DEFAULT、COMMENT、AUTO_INCREMENT 都得自己带上。
     */
    private function makeColumnDefinition(array $item): string
    {
        $definition = $item['COLUMN_TYPE'];
        $definition .= $item['IS_NULLABLE'] === 'YES' ? ' NULL' : ' NOT NULL';

        if ($item['COLUMN_DEFAULT'] !== null) {
            $definition .= ' DEFAULT ' . $this->quoteDefault((string) $item['DATA_TYPE'], (string) $item['COLUMN_DEFAULT']);
        } elseif ($item['IS_NULLABLE'] === 'YES') {
            $definition .= ' DEFAULT NULL';
        }

        if (str_contains((string) $item['EXTRA'], 'auto_increment')) {
            $definition .= ' AUTO_INCREMENT';
        }

        if ((string) $item['COLUMN_COMMENT'] !== '') {
            $definition .= ' COMMENT ' . $this->quoteString((string) $item['COLUMN_COMMENT']);
        }

        return $definition;
    }

    private function quoteDefault(string $type, string $default): string
    {
        // 二进制列的默认值是 0xNN 字面量，加引号就变成字符串了
        if (preg_match('/^0x[0-9a-f]+$/i', $default) === 1) {
            return $default;
        }

        if (in_array($type, ['int', 'tinyint', 'smallint', 'mediumint', 'bigint', 'decimal', 'float', 'double', 'bit', 'year'], true)
            && is_numeric($default)) {
            return $default;
        }

        // CURRENT_TIMESTAMP 这类是关键字，加括号反而不合法
        if (preg_match('/^CURRENT_(TIMESTAMP|DATE|TIME)(\(\d+\))?$/i', $default) === 1) {
            return $default;
        }

        if (preg_match('/^\(.*\)$/s', $default) === 1) {
            return $default;
        }

        // now() 这类函数默认值，CHANGE COLUMN 里必须带括号
        if (preg_match('/^[A-Za-z_]+\(.*\)$/s', $default) === 1) {
            return '(' . $default . ')';
        }

        return $this->quoteString($default);
    }

    private function quoteString(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    public function makeProperties(): array
    {
        $properties = "";
        $getSet = "";
        $primaryArray = array_filter($this->tableInfo, function ($v) {
            return $v['COLUMN_KEY'] === 'PRI';
        });
        $primaryCount = count($primaryArray);
        $othersArray = array_filter($this->tableInfo, function ($v) {
            return $v['COLUMN_KEY'] !== 'PRI';
        });
        $this->tableInfo = [];
        array_push($this->tableInfo, ...$primaryArray, ...$othersArray);
        // 视图没有主键，Doctrine 会直接拒绝加载，这里给第一列挂一个占位主键
        $this->isView = $this->isViewTable();
        $this->syntheticIdColumn = null;
        if ($primaryCount === 0 && count($this->tableInfo) > 0 && $this->isView) {
            $this->syntheticIdColumn = (string) $this->tableInfo[0]['COLUMN_NAME'];
        }
        foreach ($this->tableInfo as $item) {
            $type = $item['DATA_TYPE'];
            $columnName = $item['COLUMN_NAME'];
            if ($this->ucfirst === 'true') {
                $columnName = $this->upper($columnName);
            }
            $isNullable = $item['IS_NULLABLE'];
            $columnDefault = $item['COLUMN_DEFAULT'];
            $characterMaximumLength = $item['CHARACTER_MAXIMUM_LENGTH'];
            $numericPrecision = $item['NUMERIC_PRECISION'];
            $numericScale = $item['NUMERIC_SCALE'];
            $columnComment = $item['COLUMN_COMMENT'];
            $isPrimaryKey = ($item['COLUMN_KEY'] === 'PRI');
            $isAutoIncrement = ($item['EXTRA'] === 'auto_increment');
            $nullable = "";
            $nullableType = "";
            if ($isNullable === "YES") {
                $nullable = "nullable: true";
                $nullableType = "?";
            } else {
                if ($type === 'json') {
                    $columnDefault = "[]";
                }
            }
            $varType = match ($type) {
                "bigint", "decimal", "varchar", "char", "text", "mediumtext", "longtext", "enum" => "string",
                "smallint", "tinyint", "mediumint", "year" => "int",
                "double" => "float",
                "set", "json" => "array",
                "date", "time", "datetime", "timestamp" => "\DateTimeInterface",
                default => $type,
            };
            $ormColumnParam = [];
            if ($this->ucfirst === 'true') {
                $ormColumnParam[] = "name: " . $this->export($item['COLUMN_NAME']);
            }
            $ormColumnOptionParam = [];
            if (in_array($type, ["int", "smallint", "tinyint", "mediumint", "bigint", "float", "double", "decimal", "char",
                "varchar", "varbinary", "binary", "blob", "mediumblob", "longblob", "enum", "text", "mediumtext", "longtext", "set", "json", "date", "time", "datetime", "timestamp", "year"])) {
                if ($type === 'smallint') {
                    $ormColumnParam[] = "type: Types::SMALLINT";
                } else if ($type === 'bigint') {
                    $ormColumnParam[] = "type: Types::BIGINT";
                } else if ($type === 'decimal') {
                    $ormColumnParam[] = "type: Types::DECIMAL";
                    $ormColumnParam[] = "precision: $numericPrecision";
                    $ormColumnParam[] = "scale: $numericScale";
                } else if (in_array($type, ['binary', 'varbinary'])) {
                    $ormColumnParam[] = "type: Types::BINARY";
                } else if ($type === 'blob' || $type === 'mediumblob' || $type === 'longblob') {
                    $ormColumnParam[] = "type: Types::BLOB";
                } else if ($type === 'text' || $type === 'mediumtext' || $type === 'longtext') {
                    $ormColumnParam[] = "type: Types::TEXT";
                } else if ($type === 'set') {
                    $ormColumnParam[] = "type: Types::SIMPLE_ARRAY";
                } else if ($type === 'enum') {
                    $ormColumnParam[] = "type: Types::STRING";
                } else if ($type === 'json') {
                    $ormColumnParam[] = "type: Types::JSON";
                } else if ($type === 'date') {
                    $ormColumnParam[] = "type: Types::DATE_MUTABLE";
                } else if ($type === 'time') {
                    $ormColumnParam[] = "type: Types::TIME_MUTABLE";
                } else if (in_array($type, ['datetime', 'timestamp'])) {
                    $ormColumnParam[] = "type: Types::DATETIME_MUTABLE";
                }
                if (in_array($type, ['char', 'varchar', 'binary', 'varbinary'])) {
                    $ormColumnParam[] = "length: {$characterMaximumLength}";
                }
                if (!empty($nullable)) {
                    $ormColumnParam[] = $nullable;
                }
                if (!empty($columnComment)) {
                    $ormColumnOptionParam[] = "\"comment\" => " . $this->export($columnComment);
                }
                if ($type === "char") {
                    $ormColumnOptionParam[] = "\"fixed\" => true";
                }
                if (in_array($type, ["int", "smallint", "tinyint", "mediumint", "bigint", "float", "double", "decimal", "year"])) {
                    if (isset($columnDefault)) {
                        $ormColumnOptionParam[] = "\"default\" => " . (is_numeric($columnDefault) ? $columnDefault : $this->export((string) $columnDefault));
                    }
                } else if (in_array($type, ["set", "char", "varchar", 'binary', 'varbinary'])) {
                    if (isset($columnDefault)) {
                        $ormColumnOptionParam[] = "\"default\" => " . $this->export((string) $columnDefault);
                    }
                } else if (in_array($type, ["date", "time", "datetime", "timestamp"])) {
                    if (isset($columnDefault)) {
                        $ormColumnOptionParam[] = "\"default\" => " . $this->export((string) $columnDefault);
                    }
                }
                if (!empty($ormColumnOptionParam)) {
                    $ormColumnParam[] = "options: [" . implode(', ', $ormColumnOptionParam) . "]";
                }
                if ($this->needColumnDefinition($type, (string) $item['COLUMN_TYPE'])) {
                    $ormColumnParam[] = "columnDefinition: " . $this->export($this->makeColumnDefinition($item));
                }
                $isSyntheticId = ($this->syntheticIdColumn !== null && $item['COLUMN_NAME'] === $this->syntheticIdColumn);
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
                if (in_array($type, ['binary', 'varbinary', 'blob', 'mediumblob', 'longblob'])) {
                    if (isset($columnDefault)) {
                        $properties .= "    private \${$columnName} = " . (preg_match('/^0x[0-9a-f]+$/i', (string) $columnDefault) ? $columnDefault : $this->export((string) $columnDefault)) . ";" . PHP_EOL . PHP_EOL;
                    } else {
                        $properties .= "    private \${$columnName} = null;" . PHP_EOL . PHP_EOL;
                    }
                } else if (in_array($type, ['bigint', 'decimal', 'char', 'varchar', 'enum'])) {
                    if (isset($columnDefault)) {
                        $properties .= "    private ?{$varType} \${$columnName} = " . $this->export((string) $columnDefault) . ";" . PHP_EOL . PHP_EOL;
                    } else {
                        $properties .= "    private ?{$varType} \${$columnName} = null;" . PHP_EOL . PHP_EOL;
                    }
                } else if ($type == 'set') {
                    if (isset($columnDefault)) {
                        $columnDefault = '[' . implode(', ', array_map(fn ($v) => $this->export($v), explode(",", $columnDefault))) . ']';
                        $properties .= "    private ?{$varType} \${$columnName} = {$columnDefault};" . PHP_EOL . PHP_EOL;
                    } else {
                        $properties .= "    private ?{$varType} \${$columnName} = null;" . PHP_EOL . PHP_EOL;
                    }
                } else {
                    if (isset($columnDefault)) {
                        if (in_array($type, ['date', 'time', 'datetime', 'timestamp', 'year', 'text', 'mediumtext', 'longtext'])) {
                            $columnDefault = 'null';
                        } elseif ($type === 'json') {
                            $columnDefault = '[]';
                        } elseif (is_numeric($columnDefault)) {
                            $columnDefault = $this->export($columnDefault + 0);
                        } else {
                            $columnDefault = $this->export((string) $columnDefault);
                        }
                        $properties .= "    private ?{$varType} \${$columnName} = {$columnDefault};" . PHP_EOL . PHP_EOL;
                    } else {
                        $properties .= "    private ?{$varType} \${$columnName} = null;" . PHP_EOL . PHP_EOL;
                    }
                }
            }
            $functionName = $this->upperName($item['COLUMN_NAME']);
            if (in_array($type, ["int", "smallint", "bigint", "tinyint", "mediumint", "float", "double", "decimal", "enum", "char",
                "varchar", "text", "mediumtext", "longtext", "set", "json", "date", "time", "datetime", "timestamp", "year"])) {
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
            if (in_array($type, ["varbinary", "binary", "blob", 'mediumblob', 'longblob'])) {
                $getSet .= "    public function get{$functionName}()" . PHP_EOL;
                $getSet .= "    {" . PHP_EOL;
                $getSet .= "        return \$this->{$columnName};" . PHP_EOL;
                $getSet .= "    }" . PHP_EOL . PHP_EOL;
                $getSet .= "    public function set{$functionName}(\${$columnName}): static" . PHP_EOL;
                $getSet .= "    {" . PHP_EOL;
                $getSet .= "        \$this->{$columnName} = \${$columnName};" . PHP_EOL;
                $getSet .= PHP_EOL;
                $getSet .= "        return \$this;" . PHP_EOL;
                $getSet .= "    }" . PHP_EOL . PHP_EOL;
            }
        }
        return [rtrim($properties), rtrim($getSet)];
    }
}
