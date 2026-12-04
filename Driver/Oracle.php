<?php

namespace Doctrine\Helper\Driver;

use Doctrine\DBAL\Connection;

class Oracle extends Driver
{
    public function getTableList(): array
    {
        $rs = $this->connection->fetchAllAssociative("SELECT TABLE_NAME FROM sys.user_tables");
        return array_column($rs, 'TABLE_NAME');
    }

    public function getTableInfo(string $tableName = ""): array
    {
        $sql = <<<EOF
SELECT   c.*,
         d.comments
FROM     user_tab_columns c
inner join user_col_comments d
on d.TABLE_NAME = c.TABLE_NAME
    AND    d.COLUMN_NAME = c.COLUMN_NAME
WHERE    c.table_name = UPPER('{$tableName}')
ORDER BY c.column_id
EOF;
        return $this->connection->fetchAllAssociative($sql);
    }

    public function getKeyIndexes(): array
    {
        $sql = <<<EOF
SELECT uind_col.index_name AS name,
       (
           SELECT uind.index_type
           FROM   user_indexes uind
           WHERE  uind.index_name = uind_col.index_name
       ) AS type,
       decode(
               (
                   SELECT uind.uniqueness
                   FROM   user_indexes uind
                   WHERE  uind.index_name = uind_col.index_name
               ),
               'NONUNIQUE',
               0,
               'UNIQUE',
               1
       ) AS is_unique,
       uind_col.column_name AS column_name,
       uind_col.column_position AS column_pos,
       (
           SELECT ucon.constraint_type
           FROM   user_constraints ucon
           WHERE  ucon.index_name = uind_col.index_name
             AND  ucon.table_name = uind_col.table_name
       ) AS is_primary
FROM      user_ind_columns uind_col
WHERE     uind_col.table_name = '{$this->tableName}'
ORDER BY  uind_col.column_position ASC
EOF;
        return $this->connection->fetchAllAssociative($sql);
    }

    public function makeIndexes(): string
    {

        $rs = $this->getKeyIndexes();
        $rs = array_filter($rs, function($v){
            return $v['IS_PRIMARY'] !== 'P';
        });
        if (empty($rs)) {
            return "";
        }
        $indexes = [];
        $indexArray = [];
        foreach ($rs as $r) {
            if (isset($indexArray[$r['NAME']])) {
                $indexArray[$r['NAME']]['Column_name'][] = $r['COLUMN_NAME'];
            } else {
                $indexArray[$r['NAME']] = [
                    'Non_unique' => 1 - $r['IS_UNIQUE'], // $r['IS_UNIQUE'] == '1' ? '0' : '1'
                    'Column_name' => [$r['COLUMN_NAME']]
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

    private function getPrimaryKey(): array
    {
        $rs = $this->getKeyIndexes();
        $rs = array_filter($rs, function($v){
            return $v['IS_PRIMARY'] === 'P';
        });
        return array_column($rs, 'COLUMN_NAME');
    }

    private function getSequence(): array
    {
        $sql = "SELECT * FROM sys.USER_SEQUENCES";
        $rs = $this->connection->fetchAllAssociative($sql);
        return array_column($rs, null, 'SEQUENCE_NAME');
    }

    /**
     * NUMBER 的精度和 DATE 的时分秒，Doctrine 都表达不出来，
     * 用 columnDefinition 把库里的真实定义原样保留。
     */
    private function needColumnDefinition(string $type): bool
    {
        return in_array($type, ['NUMBER', 'DATE'], true);
    }

    private function makeColumnDefinition(array $item, bool $isAutoIncrement): string
    {
        $type = $item['DATA_TYPE'];
        $definition = $type;

        if ($type === 'NUMBER') {
            $precision = $item['DATA_PRECISION'];
            $scale = $item['DATA_SCALE'];
            if ($precision !== null && $precision !== '') {
                $definition .= '(' . $precision;
                if ($scale !== null && $scale !== '') {
                    $definition .= ',' . $scale;
                }
                $definition .= ')';
            }
        }

        // Oracle 要求 DEFAULT 在 NULL / NOT NULL 之前
        if ($isAutoIncrement) {
            // 自增列靠序列默认值取号，丢了这一列就插不进去
            if ($item['DATA_DEFAULT'] !== null && trim((string) $item['DATA_DEFAULT']) !== '') {
                $definition .= ' DEFAULT ' . trim((string) $item['DATA_DEFAULT']);
            }
        } else {
            $default = $this->normalizeDefault($item['DATA_DEFAULT']);
            if ($default !== null && $default !== '') {
                $definition .= ' DEFAULT ' . $this->quoteLiteral($type, $default);
            }
        }

        // 可空列不写 NULL，Oracle 的 MODIFY 不接受把可空列显式声明为 NULL
        if ($item['NULLABLE'] !== 'Y') {
            $definition .= ' NOT NULL';
        }

        return $definition;
    }

    private function quoteLiteral(string $type, string $value): string
    {
        $upper = strtoupper(trim($value));

        if (in_array($upper, ['SYSDATE', 'SYSTIMESTAMP', 'CURRENT_DATE', 'CURRENT_TIMESTAMP', 'LOCALTIMESTAMP'], true)) {
            return $upper;
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_$#]*\s*\(/', $value) === 1) {
            return $value;
        }

        if ($type === 'NUMBER' && is_numeric($value)) {
            return $value;
        }

        return "'" . str_replace("'", "''", $value) . "'";
    }

    /**
     * 只有字面量默认值才能写进 ORM 的 options，函数（SYSDATE、序列）表达不了。
     */
    private function isLiteralDefault(string $type, ?string $default): bool
    {
        if ($default === null || $default === '') {
            return false;
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_$#]*\s*\(/', $default) === 1) {
            return false;
        }

        $functions = ['SYSDATE', 'SYSTIMESTAMP', 'CURRENT_DATE', 'CURRENT_TIMESTAMP', 'LOCALTIMESTAMP', 'USER', 'UID', 'NULL'];
        if (in_array(strtoupper(trim($default)), $functions, true)) {
            return false;
        }

        return true;
    }

    /**
     * 从 DATA_DEFAULT 里认出序列名。Oracle 返回的形态随版本不同：
     * "DH"."SEQ_MAIN"."NEXTVAL"、DH.SEQ_MAIN.NEXTVAL、SEQ_MAIN.NEXTVAL。
     */
    private function sequenceNameFromDefault(?string $default): string
    {
        if ($default === null || trim($default) === '') {
            return '';
        }

        if (preg_match('/(?:^|\.)\s*"?([A-Za-z0-9_$#]+)"?\s*\.\s*"?NEXTVAL"?\s*$/i', trim($default), $match) === 1) {
            return $match[1];
        }

        return '';
    }

    public function makeProperties(): array
    {
        $properties = "";
        $getSet = "";
        $sequenceMap = $this->getSequence();
        $primaryColumn = $this->getPrimaryKey();
        $primaryCount = count($primaryColumn);
        $primaryArray = array_filter($this->tableInfo, function ($v) use ($primaryColumn) {
            return in_array($v['COLUMN_NAME'], $primaryColumn);
        });
        $othersArray = array_filter($this->tableInfo, function ($v) use ($primaryColumn) {
            return !in_array($v['COLUMN_NAME'], $primaryColumn);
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
            $isNullable = $item['NULLABLE'];
            $columnDefault = $this->normalizeDefault($item['DATA_DEFAULT']);
            $characterMaximumLength = $item['CHAR_LENGTH'];
            $numericPrecision = $item['DATA_PRECISION'] ?? 10;
            $numericScale = $item['DATA_SCALE'] ?? 0;
            $columnComment = $item['COMMENTS'];
            $isPrimaryKey = in_array($item['COLUMN_NAME'], $primaryColumn);
            $sequenceKey = $this->sequenceNameFromDefault($item['DATA_DEFAULT']);
            $isAutoIncrement = $sequenceKey !== '' && isset($sequenceMap[$sequenceKey]);
            $nullable = "";
            $nullableType = "";
            $ormColumnParam = [];
            $ormColumnOptionParam = [];
            if ($isNullable === "Y") {
                $nullable = "nullable: true";
                $nullableType = "?";
            }
            if ($this->ucfirst === 'true') {
                $ormColumnParam[] = "name: " . $this->export($item['COLUMN_NAME']);
            }
            $varType = $type;
            if(in_array($type, ["CHAR", "NCHAR", "VARCHAR2", "VARCHAR", "NVARCHAR2", 'CLOB', 'NCLOB', 'BLOB', 'UROWID'])){
                $varType = "string";
            }else if($type === 'NUMBER'){
                $varType = (int) $numericScale > 0 ? "string" : "int";
            }else if(in_array($type, ["FLOAT", "BINARY_FLOAT", "BINARY_DOUBLE"])){
                $varType = "float";
            }else if(str_starts_with($type, "TIMESTAMP") || $type == "DATE"){
                $varType = "\DateTimeInterface";
            }
            if(in_array($type, ["CHAR", "NCHAR", "VARCHAR2", "VARCHAR", "NVARCHAR2", 'NUMBER', "FLOAT", "BINARY_FLOAT", "BINARY_DOUBLE", 'CLOB', 'NCLOB', 'BLOB', 'UROWID', "DATE", "RAW"]) || str_starts_with($type, "TIMESTAMP")){
                if ($type === 'NUMBER' && (int) $numericScale > 0) {
                    $ormColumnParam[] = "type: Types::DECIMAL";
                    $ormColumnParam[] = "precision: {$numericPrecision}";
                    $ormColumnParam[] = "scale: {$numericScale}";
                } elseif (in_array($type, ["FLOAT", "BINARY_FLOAT", "BINARY_DOUBLE"])) {
                    $ormColumnParam[] = "type: Types::FLOAT";
                    $ormColumnParam[] = "precision: $numericPrecision";
                    $ormColumnParam[] = "scale: $numericScale";
                }else if(str_starts_with($type, "TIMESTAMP") || $type == "DATE"){
                    if($type == "DATE"){
                        // Oracle 的 DATE 带时分秒，不能当纯日期处理
                        $ormColumnParam[] = "type: Types::DATETIME_MUTABLE";
                    } else if(str_ends_with($type, "TIME ZONE")){
                        $ormColumnParam[] = "type: Types::DATETIMETZ_MUTABLE";
                    }else{
                        $ormColumnParam[] = "type: Types::DATETIME_MUTABLE";
                    }
                }else if($type == 'RAW'){
                    $ormColumnParam[] = "type: Types::BINARY";
                }
                if (in_array($type, ["CHAR", "NCHAR", "VARCHAR2", "VARCHAR", "NVARCHAR2"])) {
                    $ormColumnParam[] = "length: {$characterMaximumLength}";
                }
                if (!empty($nullable)) {
                    $ormColumnParam[] = $nullable;
                }
                if (!empty($columnComment)) {
                    $ormColumnOptionParam[] = "\"comment\" => " . $this->export($columnComment);
                }
                if (in_array($type, ['CHAR', 'NCHAR'])) {
                    $ormColumnOptionParam[] = "\"fixed\" => true";
                }
                if (!$isAutoIncrement && $this->isLiteralDefault($type, $columnDefault)) {
                    $ormColumnOptionParam[] = "\"default\" => " . $this->export($columnDefault);
                }
                if ($this->needColumnDefinition($type)) {
                    $ormColumnParam[] = "columnDefinition: " . $this->export($this->makeColumnDefinition($item, $isAutoIncrement));
                }
                if (!empty($ormColumnOptionParam)) {
                    $ormColumnParam[] = "options: [" . implode(', ', $ormColumnOptionParam) . "]";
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
                            // Oracle 没有原生自增列，序列 + SEQUENCE 策略才对得上
                            $strategy = "strategy: \"SEQUENCE\"";
                        } else {
                            $strategy = "strategy: \"NONE\"";
                        }
                        $properties .= "    #[ORM\GeneratedValue({$strategy})]" . PHP_EOL;
                        if ($isAutoIncrement) {
                            $sequenceName = $sequenceMap[$sequenceKey]['SEQUENCE_NAME'];
                            $allocationSize = $sequenceMap[$sequenceKey]['INCREMENT_BY'];
                            $initialValue = $sequenceMap[$sequenceKey]['MIN_VALUE'];
                            $properties .= "    #[ORM\SequenceGenerator(sequenceName: " . $this->export($sequenceName) . ", allocationSize: {$allocationSize}, initialValue: {$initialValue})]" . PHP_EOL;
                        }
                    }
                }
                if($type == 'RAW'){
                    if (isset($columnDefault)) {
                        $properties .= "    private \${$columnName} = {$columnDefault};" . PHP_EOL . PHP_EOL;
                    } else {
                        $properties .= "    private \${$columnName} = null;" . PHP_EOL . PHP_EOL;
                    }
                }else if (in_array($type, ['NUMBER', "FLOAT", "BINARY_FLOAT", "BINARY_DOUBLE"])) {
                    if (isset($columnDefault) && !$isAutoIncrement) {
                        if (!is_numeric($columnDefault)) {
                            $columnDefault = 'null';
                        } else {
                            $columnDefault = $varType === 'int' ? (int) $columnDefault : $this->export($columnDefault);
                        }
                        $properties .= "    private ?{$varType} \${$columnName} = {$columnDefault};" . PHP_EOL . PHP_EOL;
                    } else {
                        $properties .= "    private ?{$varType} \${$columnName} = null;" . PHP_EOL . PHP_EOL;
                    }
                } else if(str_starts_with($type, "TIMESTAMP") || $type == "DATE"){
                    $properties .= "    private ?{$varType} \${$columnName} = null;" . PHP_EOL . PHP_EOL;
                }else{
                    if (isset($columnDefault)) {
                        $properties .= "    private ?{$varType} \${$columnName} = " . $this->export($columnDefault) . ";" . PHP_EOL . PHP_EOL;
                    } else {
                        $properties .= "    private ?{$varType} \${$columnName} = null;" . PHP_EOL . PHP_EOL;
                    }
                }
            }
            $functionName = $this->upperName($item['COLUMN_NAME']);
            if(in_array($type, ["CHAR", "NCHAR", "VARCHAR2", "VARCHAR", "NVARCHAR2", 'NUMBER', "FLOAT", "BINARY_FLOAT", "BINARY_DOUBLE"]) || str_starts_with($type, "TIMESTAMP")){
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
            if(in_array($type, ["RAW"])){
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