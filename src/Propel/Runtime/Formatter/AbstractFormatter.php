<?php

declare(strict_types = 1);

namespace Propel\Runtime\Formatter;

use LogicException;
use Propel\Runtime\ActiveQuery\BaseModelCriteria;
use Propel\Runtime\ActiveQuery\RelationPopulator;
use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Propel\Runtime\DataFetcher\DataFetcherInterface;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Perpl;
use function array_any;
use function array_combine;
use function array_keys;

/**
 * Abstract class for query formatter
 *
 * @template RowFormat
 * @template ListType of \Traversable
 */
abstract class AbstractFormatter
{
    protected string|null $dbName = null;

    /**
     * @var class-string<RowFormat>|null
     */
    protected string|null $class = null;

    /**
     * @var class-string<\Propel\Runtime\Map\TableMap>|null
     */
    protected TableMap|string|null $tableMap = null;

    /**
     * @var array<\Propel\Runtime\ActiveQuery\RelationPopulator>
     */
    protected array $relatedModelsToPopulate = [];

    /**
     * @var array<string, string>
     */
    protected array $columnNames = [];

    protected bool $hasLimit = false;

    /**
     * @var array<\Propel\Runtime\ActiveRecord\ActiveRecordInterface>
     */
    protected array $currentObjects = [];

    /**
     * @var \Propel\Runtime\DataFetcher\DataFetcherInterface|null
     */
    protected DataFetcherInterface|null $dataFetcher = null;

    /**
     * @param \Propel\Runtime\ActiveQuery\BaseModelCriteria|null $criteria
     * @param \Propel\Runtime\DataFetcher\DataFetcherInterface|null $dataFetcher
     */
    public function __construct(?BaseModelCriteria $criteria = null, ?DataFetcherInterface $dataFetcher = null)
    {
        if ($criteria !== null) {
            $this->init($criteria, $dataFetcher);
        }
    }

    /**
     * @param \Propel\Runtime\DataFetcher\DataFetcherInterface $dataFetcher
     *
     * @return void
     */
    public function setDataFetcher(DataFetcherInterface $dataFetcher): void
    {
        $this->dataFetcher = $dataFetcher;
    }

    /**
     * @return \Propel\Runtime\DataFetcher\DataFetcherInterface|null
     */
    public function getDataFetcher(): DataFetcherInterface|null
    {
        return $this->dataFetcher;
    }

    /**
     * Define the hydration schema based on a query object.
     * Fills the Formatter's properties using a Criteria as source
     *
     * @param \Propel\Runtime\ActiveQuery\BaseModelCriteria $criteria
     * @param \Propel\Runtime\DataFetcher\DataFetcherInterface|null $dataFetcher
     *
     * @throws \LogicException
     *
     * @return $this The current formatter object
     */
    public function init(BaseModelCriteria $criteria, ?DataFetcherInterface $dataFetcher = null)
    {
        $this->dbName = $criteria->getDbName();
        /** @var class-string<RowFormat> $modelClassName */
        $modelClassName = $criteria->getModelName();
        if (!$modelClassName) {
            throw new LogicException('Cannot initialize formatter on a criteria without model class name (`modelName`)');
        }
        $this->setClass($modelClassName);
        $this->setRelatedModelsToPopulate($criteria->getRelatedModelsToPopulate());
        $this->columnNames = $this->getColumnNamesFromQuery($criteria);
        $this->hasLimit = $criteria->getLimit() != -1;
        if ($dataFetcher) {
            $this->setDataFetcher($dataFetcher);
        }

        return $this;
    }

    /**
     * @param \Propel\Runtime\ActiveQuery\BaseModelCriteria $query
     *
     * @return array<string>
     */
    protected function getColumnNamesFromQuery(BaseModelCriteria $query): array
    {
        $selects = $query->getSelectColumns();
        $as = array_keys($query->getAsColumns());

        return [...$selects, ...$as];
    }

    // DataObject getters & setters

    /**
     * @param string $dbName
     *
     * @return void
     */
    public function setDbName(string $dbName): void
    {
        $this->dbName = $dbName;
    }

    /**
     * @return string|null
     */
    public function getDbName(): ?string
    {
        return $this->dbName;
    }

    /**
     * @psalm-param class-string<RowFormat> $class
     *
     * @param string $class
     *
     * @return void
     */
    public function setClass(string $class): void
    {
        $this->class = $class;
        $this->tableMap = $class::TABLE_MAP;
    }

    /**
     * @return string|null
     */
    public function getClass(): ?string
    {
        return $this->class;
    }

    /**
     * @param array $withs
     *
     * @return void
     */
    public function setRelatedModelsToPopulate(array $withs = []): void
    {
        $this->relatedModelsToPopulate = $withs;
    }

    /**
     * @return array<\Propel\Runtime\ActiveQuery\RelationPopulator>
     */
    public function getRelatedModelsToPopulate(): array
    {
        return $this->relatedModelsToPopulate;
    }

    /**
     * @deprecated Use aptly named {static::setRelatedModelsToPopulate()}
     *
     * @param array $withs
     *
     * @return void
     */
    public function setWith(array $withs = []): void
    {
        $this->relatedModelsToPopulate = $withs;
    }

    /**
     * @deprecated Use aptly named {static::getRelatedModelsToPopulate()}
     *
     * @return array<\Propel\Runtime\ActiveQuery\RelationPopulator>
     */
    public function getWith(): array
    {
        return $this->relatedModelsToPopulate;
    }

    /**
     * @deprecated Use {@see static::setColumnNames()}.
     *
     * @param array<string, string> $asColumns
     *
     * @return void
     */
    public function setAsColumns(array $asColumns = []): void
    {
        $this->setColumnNames(array_keys($asColumns));
    }

    /**
     * @param array<string> $columnNames
     *
     * @return void
     */
    public function setColumnNames(array $columnNames = []): void
    {
        $this->columnNames = $columnNames;
    }

    /**
     * @deprecated Use {@see static::getColumnNames()}.
     *
     * @return array<string>
     */
    public function getAsColumns(): array
    {
        return array_combine($this->columnNames, $this->columnNames);
    }

    /**
     * @return array<string>
     */
    public function getColumnNames(): array
    {
        return $this->columnNames;
    }

    /**
     * @param bool $hasLimit
     *
     * @return void
     */
    public function setHasLimit(bool $hasLimit = false): void
    {
        $this->hasLimit = $hasLimit;
    }

    /**
     * @return bool
     */
    public function hasLimit(): bool
    {
        return $this->hasLimit;
    }

    /**
     * Returns a Collection object or a simple array.
     *
     * @return ListType
     */
    protected function getCollection()
    {
        $class = $this->getCollectionClassName();
        if (!$class) {
            $collection = [];
        } else {
            $collection = new $class();
            $collection->setModel((string)$this->class);
            $collection->setFormatter($this);
        }

        /** @var ListType $collection */
        return $collection;
    }

    /**
     * @psalm-return class-string<\Propel\Runtime\Collection\Collection<RowFormat>|null
     *
     * @return string|null
     */
    public function getCollectionClassName(): ?string
    {
        return null;
    }

    /**
     * Formats an ActiveRecord object
     *
     * @param \Propel\Runtime\ActiveRecord\ActiveRecordInterface|null $record the object to format
     *
     * @return mixed|null The original record
     */
    public function formatRecord(?ActiveRecordInterface $record = null)
    {
        return $record;
    }

    /**
     * @param \Propel\Runtime\DataFetcher\DataFetcherInterface|null $dataFetcher
     *
     * @return ListType
     */
    abstract public function format(?DataFetcherInterface $dataFetcher = null);

    /**
     * @param \Propel\Runtime\DataFetcher\DataFetcherInterface|null $dataFetcher
     *
     * @return RowFormat|null
     */
    abstract public function formatOne(?DataFetcherInterface $dataFetcher = null);

    /**
     * @return bool
     */
    abstract public function isObjectFormatter(): bool;

    /**
     * @throws \Propel\Runtime\Exception\PropelException
     *
     * @return void
     */
    public function checkInit(): void
    {
        if ($this->tableMap === null) {
            throw new PropelException('You must initialize a formatter object before calling format() or formatOne()');
        }
    }

    /**
     * @return \Propel\Runtime\Map\TableMap
     */
    public function getTableMap(): TableMap
    {
        return Perpl::getServiceContainer()->getDatabaseMap($this->dbName)->getTableByPhpName((string)$this->class);
    }

    /**
     * @return bool
     */
    protected function populatesListOnTarget(): bool
    {
        return array_any($this->relatedModelsToPopulate, fn (RelationPopulator $p) => $p->populatesListOnTarget());
    }

    /**
     * Gets a Propel object hydrated from a selection of columns in statement row
     *
     * @param array $row associative array indexed by column number,
     *                      as returned by DataFetcher::fetch()
     * @param string $class The classname of the object to create
     * @param int $col The start column for the hydration (modified)
     *
     * @return \Propel\Runtime\ActiveRecord\ActiveRecordInterface
     */
    public function getSingleObjectFromRow(array $row, string $class, int &$col = 0): ActiveRecordInterface
    {
        $obj = new $class();
        $col = $obj->hydrate($row, $col, false, $this->getDataFetcher()->getIndexType());

        /** @phpstan-var \Propel\Runtime\ActiveRecord\ActiveRecordInterface */
        return $obj;
    }
}
