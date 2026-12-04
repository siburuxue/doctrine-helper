<?php

namespace Doctrine\Helper\Driver;

use Doctrine\DBAL\Connection;

abstract class Driver
{
    public string $tableName = '';
    public array $tableInfo = [];
    public string $entityName = "";
    public string $schemaStr = "";
    public string $schemaName = "";

    /** 当前表是否为视图 */
    protected bool $isView = false;

    /** 视图没有主键时，被挂上占位 #[ORM\Id] 的列名 */
    protected ?string $syntheticIdColumn = null;

    public function __construct(
        public string $namespace,
        public string $type,
        public string $tableList,
        public string $ucfirst,
        public string $withoutTablePrefix,
        public string $database,
        public string $entityDir,
        public string $repositoryDir,
        public Connection $connection,
        public string $schema,
    ) {
        if (empty($namespace)) {
            $this->namespace = "App\\Entity";
        }
        if (empty($type)) {
            $this->type = "attribute";
        }
        if (!empty($this->schema)) {
            $this->schemaStr = ", schema: " . $this->export($this->schema);
            $this->schemaName = $this->schema;
        } else {
            $this->schemaName = 'public';
        }
    }

    abstract public function getTableList();

    abstract public function getTableInfo();

    abstract public function makeIndexes();

    /**
     * 判断当前表是否为视图。视图没有主键，Doctrine 拒绝加载，
     * 需要给一列挂占位主键才能通过。
     *
     * 只有表列表里会带出视图的驱动需要覆盖：MySQL 的 SHOW TABLES 包含视图，
     * 其余驱动的表列表只查实体表，视图走不到实体生成。
     */
    public function isViewTable(string $tableName = ''): bool
    {
        return false;
    }

    /**
     * 占位列上 #[ORM\Id] 的说明注释，写进生成的实体源码。
     */
    protected function syntheticIdComment(): string
    {
        return "    /**" . PHP_EOL
            . "     * 当前对象是视图，数据库里没有主键。此属性仅为满足 Doctrine 对实体主键的要求，" . PHP_EOL
            . "     * 避免加载时报 \"No identifier/primary key specified\" 而中断，" . PHP_EOL
            . "     * 不参与任何业务逻辑，不要用它做唯一标识或关联。" . PHP_EOL
            . "     */" . PHP_EOL;
    }

    abstract public function makeProperties();

    public static function create(
        string $namespace,
        string $type,
        string $tableList,
        string $ucfirst,
        string $withoutTablePrefix,
        string $database,
        string $entityDir,
        string $repositoryDir,
        Connection $connection,
        string $schema,
    ) {
        return new static(
            $namespace,
            $type,
            $tableList,
            $ucfirst,
            $withoutTablePrefix,
            $database,
            $entityDir,
            $repositoryDir,
            $connection,
            $schema,
        );
    }

    public function import(): void
    {
        $tableList = static::getTableList();
        if (!empty($this->tableList)) {
            $tables = trim($this->tableList, ',');
            $tables = explode(',', $tables);
            $diff = array_diff($tables, $tableList);
            if(!empty($diff)){
                throw new \Exception("Tables is not exist: " . implode(", ", $diff));
            }
            $tableList = $tables;
        }
        foreach ($tableList as $tableName) {
            $this->tableName = $tableName;
            $this->do($this->tableName);
        }
    }

    public function do($tableName): void
    {
        $this->tableInfo = $this->getTableInfo($tableName);
        $this->makeEntity($tableName);
        $this->makeRepository();
    }

    private function makeRepository(): void
    {
        $fileName = $this->entityName . "Repository.php";
        $filePath = $this->repositoryDir . $fileName;
        if (!file_exists($filePath)) {
            $content = <<<EOF
<?php

namespace App\Repository;

use {$this->namespace}\\{$this->entityName};
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<{$this->entityName}>
 *
 * @method {$this->entityName}|null find(\$id, \$lockMode = null, \$lockVersion = null)
 * @method {$this->entityName}|null findOneBy(array \$criteria, array \$orderBy = null)
 * @method {$this->entityName}[]    findAll()
 * @method {$this->entityName}[]    findBy(array \$criteria, array \$orderBy = null, \$limit = null, \$offset = null)
 */
class {$this->entityName}Repository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry \$registry)
    {
        parent::__construct(\$registry, {$this->entityName}::class);
    }

//    /**
//     * @return {$this->entityName}[] Returns an array of {$this->entityName} objects
//     */
//    public function findByExampleField(\$value): array
//    {
//        return \$this->createQueryBuilder('a')
//            ->andWhere('a.exampleField = :val')
//            ->setParameter('val', \$value)
//            ->orderBy('a.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

//    public function findOneBySomeField(\$value): ?{$this->entityName}
//    {
//        return \$this->createQueryBuilder('a')
//            ->andWhere('a.exampleField = :val')
//            ->setParameter('val', \$value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}

EOF;
            file_put_contents($filePath, $content);
        } else {
            $content = file_get_contents($filePath);
            if (!str_contains($content, "@extends")) {
                $replace = <<<EOF
/**
 * @extends ServiceEntityRepository<{$this->entityName}>
 *
 * @method {$this->entityName}|null find(\$id, \$lockMode = null, \$lockVersion = null)
 * @method {$this->entityName}|null findOneBy(array \$criteria, array \$orderBy = null)
 * @method {$this->entityName}[]    findAll()
 * @method {$this->entityName}[]    findBy(array \$criteria, array \$orderBy = null, \$limit = null, \$offset = null)
 */
class {$this->entityName}Repository extends ServiceEntityRepository
EOF;
                $origin = "class {$this->entityName}Repository extends ServiceEntityRepository";
                $newContent = str_replace($origin, $replace, $content);
                file_put_contents($filePath, $newContent);
            }
        }
    }

    private function makeEntity(string $tableName): void
    {
        if (!empty($this->withoutTablePrefix) && str_starts_with($this->tableName, $this->withoutTablePrefix)) {
            $tableName = substr($tableName, strlen($this->withoutTablePrefix));
        }
        $entityName = $this->upperName($tableName);
        $this->entityName = $entityName;
        $fileName = $this->entityName . ".php";
        $filePath = $this->entityDir . $fileName;
        $indexes = static::makeIndexes();
        [$properties, $getSet] = static::makeProperties();
        $content = <<<EOF
<?php

namespace {$this->namespace};

use App\Repository\\{$entityName}Repository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Table(name: {$this->export($this->tableName)}{$this->schemaStr})]{$indexes}
#[ORM\Entity(repositoryClass: {$entityName}Repository::class)]
class {$entityName}
{
{$properties}

{$getSet}
}

EOF;
        $tmpPath = $filePath . '.tmp';
        if (false === file_put_contents($tmpPath, $content)) {
            throw new \RuntimeException("Unable to write file: {$tmpPath}");
        }
        if (!rename($tmpPath, $filePath)) {
            // Windows 上目标文件已存在时 rename 可能失败，退化为先删除再替换
            @unlink($filePath);
            if (!rename($tmpPath, $filePath)) {
                @unlink($tmpPath);
                throw new \RuntimeException("Unable to replace file: {$filePath}");
            }
        }
    }

    public function upperName(string $name): string
    {
        return str_replace("_", "", ucwords(strtolower($name), '_'));
    }

    /**
     * 把库里的元数据（表名、列名、注释、默认值等）输出成 PHP 字面量。
     * 这些值里可能包含引号、反斜杠或 $，直接拼字符串会生成语法错误的源码。
     */
    protected function export(mixed $value): string
    {
        return var_export($value, true);
    }

    /**
     * 把驱动返回的默认值还原成纯值：解开 SQL 字面量引号，去掉 PG 的 ::type 转换后缀。
     */
    protected function normalizeDefault(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);
        if ($value === '') {
            return $value;
        }

        if (preg_match("/^'(.*)'::.*$/s", $value, $match)) {
            return str_replace("''", "'", $match[1]);
        }

        if (preg_match('/^"(.*)"::.*$/s', $value, $match)) {
            return str_replace('""', '"', $match[1]);
        }

        $quote = $value[0];
        if (($quote === "'" || $quote === '"') && substr($value, -1) === $quote) {
            $inner = substr($value, 1, -1);

            return $quote === "'" ? str_replace("''", "'", $inner) : str_replace('""', '"', $inner);
        }

        return preg_replace('/::[a-zA-Z_ ]+$/', '', $value);
    }

    public function upper(string $name): string
    {
        return lcfirst($this->upperName($name));
    }
}