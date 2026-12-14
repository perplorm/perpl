<?php

declare(strict_types = 1);

namespace Propel\Runtime\Collection;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\PropelQuery;
use Propel\Runtime\Collection\Exception\ReadOnlyModelException;
use Propel\Runtime\Collection\Exception\UnsupportedRelationException;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\RuntimeException;
use Propel\Runtime\Map\RelationMap;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Perpl;
use function end;
use function is_object;
use function key;
use function method_exists;
use function spl_object_id;
use function ucfirst;

/**
 * Class for iterating over a list of Propel objects
 *
 * @template RowFormat
 * @extends \Propel\Runtime\Collection\Collection<RowFormat>
 */
class ObjectCollection extends Collection
{
    /**
     * Maps PK hash to key in data array. Defaults to object hash if PK is not available.
     *
     * @var array<string|int>
     */
    protected array|null $keyIndex = null;

    /**
     * Maps object hash to key in data array.
     * Required for new objects where PK is not yet available.
     *
     * @var array<int, string|int>|null
     */
    protected array|null $objectIndex = null;

    /**
     * @param array<RowFormat> $input
     *
     * @return void
     */
    #[\Override]
    public function exchangeArray(array $input): void
    {
        $this->data = $input;
        $this->clearIndex();
    }

    /**
     * @param array<RowFormat> $data
     *
     * @return void
     */
    #[\Override]
    public function setData(array $data): void
    {
        parent::setData($data);
        $this->clearIndex();
    }

    /**
     * Save all the elements in the collection
     *
     * @param \Propel\Runtime\Connection\ConnectionInterface|null $con
     *
     * @throws \Propel\Runtime\Collection\Exception\ReadOnlyModelException
     *
     * @return void
     */
    public function save(?ConnectionInterface $con = null): void
    {
        if (!method_exists($this->getFullyQualifiedModel(), 'save')) {
            throw new ReadOnlyModelException('Cannot save objects on a read-only model');
        }
        if ($con === null) {
            $con = $this->getWriteConnection();
        }
        $con->transaction(function () use ($con): void {
            foreach ($this as $element) {
                $element->save($con);
            }
        });
    }

    /**
     * Delete all the elements in the collection
     *
     * @param \Propel\Runtime\Connection\ConnectionInterface|null $con
     *
     * @throws \Propel\Runtime\Collection\Exception\ReadOnlyModelException
     *
     * @return void
     */
    public function delete(?ConnectionInterface $con = null): void
    {
        if (!method_exists($this->getFullyQualifiedModel(), 'delete')) {
            throw new ReadOnlyModelException('Cannot delete objects on a read-only model');
        }
        if ($con === null) {
            $con = $this->getWriteConnection();
        }
        $con->transaction(function () use ($con): void {
            foreach ($this as $element) {
                $element->delete($con);
            }
        });
    }

    /**
     * Get an array of the primary keys of all the objects in the collection
     *
     * @param bool $usePrefix
     *
     * @return array<mixed> The list of the primary keys of the collection
     */
    public function getPrimaryKeys(bool $usePrefix = true): array
    {
        $ret = [];

        /** @var RowFormat $obj */
        foreach ($this as $key => $obj) {
            $key = $usePrefix ? ($this->getModel() . '_' . $key) : $key;
            $ret[$key] = $obj->getPrimaryKey();
        }

        return $ret;
    }

    /**
     * Populates the collection from an array
     * Each object is populated from an array and the result is stored
     * Does not empty the collection before adding the data from the array
     *
     * @param array<RowFormat> $arr
     *
     * @throws \Propel\Runtime\Exception\RuntimeException
     *
     * @return void
     */
    public function fromArray(array $arr): void
    {
        $class = $this->getFullyQualifiedModel();
        if (!$class) {
            throw new RuntimeException('Object collection has no model class.');
        }
        foreach ($arr as $element) {
            $obj = new $class();
            $obj->fromArray($element);
            $this->append($obj);
        }
    }

    /**
     * Get an array representation of the collection
     * Each object is turned into an array and the result is returned
     *
     * @param string|null $keyColumn If null, the returned array uses an incremental index.
     *                                        Otherwise, the array is indexed using the specified column
     * @param bool $usePrefix If true, the returned array prefixes keys
     * with the model class name ('Article_0', 'Article_1', etc).
     * @param string $keyType (optional) One of the class type constants TableMap::TYPE_PHPNAME,
     *                                        TableMap::TYPE_CAMELNAME, TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME,
     *                                        TableMap::TYPE_NUM. Defaults to TableMap::TYPE_PHPNAME.
     * @param bool $includeLazyLoadColumns (optional) Whether to include lazy loaded columns. Defaults to TRUE.
     * @param array<string, array<string|bool>> $alreadyDumpedObjects List of objects to skip to avoid recursion
     *
     * <code>
     * $bookCollection->toArray();
     * array(
     *  0 => array('Id' => 123, 'Title' => 'War And Peace'),
     *  1 => array('Id' => 456, 'Title' => 'Don Juan'),
     * )
     * $bookCollection->toArray('Id');
     * array(
     *  123 => array('Id' => 123, 'Title' => 'War And Peace'),
     *  456 => array('Id' => 456, 'Title' => 'Don Juan'),
     * )
     * $bookCollection->toArray(null, true);
     * array(
     *  'Book_0' => array('Id' => 123, 'Title' => 'War And Peace'),
     *  'Book_1' => array('Id' => 456, 'Title' => 'Don Juan'),
     * )
     * </code>
     *
     * @return array<int|string, array<string, mixed>>
     */
    public function toArray(
        ?string $keyColumn = null,
        bool $usePrefix = false,
        string $keyType = TableMap::TYPE_PHPNAME,
        bool $includeLazyLoadColumns = true,
        array $alreadyDumpedObjects = []
    ): array {
        $ret = [];
        $keyGetterMethod = 'get' . $keyColumn;

        /** @var \Propel\Runtime\ActiveRecord\ActiveRecordInterface $obj */
        foreach ($this->data as $key => $obj) {
            $key = $keyColumn === null ? $key : $obj->$keyGetterMethod();
            $key = $usePrefix ? ($this->getModel() . '_' . $key) : $key;
            $ret[$key] = $obj->toArray($keyType, $includeLazyLoadColumns, $alreadyDumpedObjects, true);
        }

        return $ret;
    }

    /**
     * Get an array representation of the collection
     *
     * @param string|null $keyColumn If null, the returned array uses an incremental index.
     *                           Otherwise, the array is indexed using the specified column
     * @param bool $usePrefix If true, the returned array prefixes keys
     * with the model class name ('Article_0', 'Article_1', etc).
     * <code>
     * $bookCollection->getArrayCopy();
     * array(
     * 0 => $book0,
     * 1 => $book1,
     * )
     * $bookCollection->getArrayCopy('Id');
     * array(
     * 123 => $book0,
     * 456 => $book1,
     * )
     * $bookCollection->getArrayCopy(null, true);
     * array(
     * 'Book_0' => $book0,
     * 'Book_1' => $book1,
     * )
     * </code>
     *
     * @return array<int|string, mixed>
     */
    #[\Override]
    public function getArrayCopy(?string $keyColumn = null, bool $usePrefix = false): array
    {
        if ($keyColumn === null && $usePrefix === false) {
            return parent::getArrayCopy();
        }
        $ret = [];
        $keyGetterMethod = 'get' . $keyColumn;
        foreach ($this as $key => $obj) {
            $key = $keyColumn === null ? $key : $obj->$keyGetterMethod();
            $key = $usePrefix ? ($this->getModel() . '_' . $key) : $key;
            $ret[$key] = $obj;
        }

        return $ret;
    }

    /**
     * Get an associative array representation of the collection
     * The first parameter specifies the column to be used for the key,
     * And the second for the value.
     *
     * <code>
     *   $res = $coll->toKeyValue('Id', 'Name');
     * </code>
     *
     * @param string $keyColumn
     * @param string|null $valueColumn
     *
     * @return array<int|string, mixed>
     */
    public function toKeyValue(string $keyColumn = 'PrimaryKey', ?string $valueColumn = null): array
    {
        $ret = [];
        $keyGetterMethod = 'get' . $keyColumn;
        $valueGetterMethod = ($valueColumn === null) ? '__toString' : ('get' . $valueColumn);
        foreach ($this as $obj) {
            $key = $obj->$keyGetterMethod();
            $ret[$key ?? 'null'] = $obj->$valueGetterMethod();
        }

        return $ret;
    }

    /**
     * Get an associative array representation of the collection.
     * The first parameter specifies the column to be used for the key.
     *
     * <code>
     *   $res = $userCollection->toKeyIndex('Name');
     *
     *   $res = [
     *       'peter' => class User #1 {$name => 'peter', ...},
     *       'hans' => class User #2 {$name => 'hans', ...},
     *       ...
     *   ]
     * </code>
     *
     * @param string $keyColumn
     *
     * @return array<int|string, mixed>
     */
    public function toKeyIndex(string $keyColumn = 'PrimaryKey'): array
    {
        $ret = [];
        $keyGetterMethod = 'get' . ucfirst($keyColumn);
        foreach ($this as $obj) {
            $ret[$obj->$keyGetterMethod()] = $obj;
        }

        return $ret;
    }

    /**
     * Get an array representation of the column.
     *
     * <code>
     *   $res = $userCollection->toKeyIndex('Name');
     *
     *   $res = [
     *       'peter',
     *       'hans',
     *       ...
     *   ]
     * </code>
     *
     * @param string $columnName
     *
     * @return list<mixed>
     */
    public function getColumnValues(string $columnName = 'PrimaryKey'): array
    {
        $ret = [];
        $keyGetterMethod = 'get' . ucfirst($columnName);
        foreach ($this as $obj) {
            $ret[] = $obj->$keyGetterMethod();
        }

        return $ret;
    }

    /**
     * Makes an additional query to populate the objects related to the
     * collection objects by a certain relation.
     *
     * Populating relations via {@see \Propel\Runtime\ActiveQuery\ModelCriteria::populateRelation()}
     * is typically 30 to 50% faster.
     *
     * @param string $relation Relation name (e.g. 'Book')
     * @param \Propel\Runtime\ActiveQuery\Criteria|null $criteria Optional Criteria object to filter the related object collection
     * @param \Propel\Runtime\Connection\ConnectionInterface|null $con Optional connection object
     *
     * @throws \Propel\Runtime\Exception\RuntimeException
     * @throws \Propel\Runtime\Collection\Exception\UnsupportedRelationException
     *
     * @return \Propel\Runtime\Collection\Collection<\Propel\Runtime\ActiveRecord\ActiveRecordInterface> The list of related objects.
     */
    public function populateRelation(
        string $relation,
        ?Criteria $criteria = null,
        ?ConnectionInterface $con = null
    ) {
        if (!Perpl::isInstancePoolingEnabled()) {
            throw new RuntimeException(__METHOD__ . ' needs instance pooling to be enabled prior to populating the collection');
        }
        $relationMap = $this->getFormatter()->getTableMap()->getRelation($relation);
        if ($this->isEmpty()) {
            // save a useless query and return an empty collection
            $relationClassName = $relationMap->getRightTable()->getModelClassName();
            $collectionClassName = $relationMap->getRightTable()->getCollectionClassName();

            /** @var \Propel\Runtime\Collection\Collection<\Propel\Runtime\ActiveRecord\ActiveRecordInterface> $collection */
            $collection = new $collectionClassName();
            $collection->setModel($relationClassName);
            /** @var \Propel\Runtime\Formatter\AbstractFormatter<\Propel\Runtime\ActiveRecord\ActiveRecordInterface, \Propel\Runtime\Collection\Collection<\Propel\Runtime\ActiveRecord\ActiveRecordInterface>> $formatter */
            $formatter = $this->getFormatter();
            $collection->setFormatter($formatter);

            return $collection;
        }

        $symRelationMap = $relationMap->getSymmetricalRelation();

        $query = PropelQuery::from($relationMap->getRightTable()->getModelClassName());
        if ($criteria !== null) {
            $query->mergeWith($criteria);
        }
        // query the db for the related objects
        $filterMethod = 'filterBy' . $symRelationMap->getName();
        $relatedObjects = $query
            ->$filterMethod($this)
            ->findObjects($con);

        if ($relationMap->getType() === RelationMap::ONE_TO_MANY) {
            $this->populateRelationManySide($relatedObjects->data, $symRelationMap->getName(), $this->data, $relationMap, !$criteria);
        } elseif ($relationMap->getType() === RelationMap::MANY_TO_ONE) {
            $this->populateRelationManySide($this->data, $relationMap->getName(), $relatedObjects->data, $symRelationMap, !$criteria);
        } else {
            throw new UnsupportedRelationException(__METHOD__ . ' does not support this relation type');
        }

        return $relatedObjects;
    }

    /**
     * @param array $manySideObjects
     * @param string $relationToOneName
     * @param array $oneSideObjects
     * @param \Propel\Runtime\Map\RelationMap $relationToMany
     * @param $bool $isFullyResolved
     *
     * @return void
     */
    protected function populateRelationManySide(
        array $manySideObjects,
        string $relationToOneName,
        array $oneSideObjects,
        RelationMap $relationToMany,
        bool $isFullyResolved
    ) {
        $relationToManyName = $relationToMany->getName();

        if ($isFullyResolved) {
            $resetPartialStatusMethod = 'resetPartial' . $relationToMany->getPluralName();
            foreach ($oneSideObjects as $sourceObject) {
                $sourceObject->initRelation($relationToManyName);
                $sourceObject->$resetPartialStatusMethod(false); // mark relation as completely resolved (not partial)
            }
        }

        $getSourceFromTarget = 'get' . $relationToOneName;
        $registerTargetOnSource = 'add' . $relationToManyName;
        foreach ($manySideObjects as $targetObject) {
            $targetObject->$getSourceFromTarget()?->$registerTargetOnSource($targetObject);
        }
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function search($element)
    {
        if (!$this->hasBuiltIndex()) {
            $this->rebuildIndex();
        }

        $objectId = spl_object_id($element);
        if (isset($this->objectIndex[$objectId])) {
            return $this->objectIndex[$objectId];
        }

        $hashCode = $this->getHashCode($element);
        if ($hashCode && isset($this->keyIndex[$hashCode])) {
            return $this->keyIndex[$hashCode];
        }

        return false;
    }

    /**
     * @return void
     */
    protected function clearIndex(): void
    {
        $this->keyIndex = null;
        $this->objectIndex = null;
    }

    /**
     * @return void
     */
    protected function rebuildIndex(): void
    {
        $this->keyIndex = [];
        $this->objectIndex = [];
        foreach ($this->data as $idx => $object) {
            $hashCode = $this->getHashCode($object);
            if ($hashCode) {
                $this->keyIndex[$hashCode] = $idx;
            }
            $this->objectIndex[spl_object_id($object)] = $idx;
        }
    }

    /**
     * @return bool
     */
    protected function hasBuiltIndex(): bool
    {
        return $this->keyIndex !== null && $this->objectIndex !== null;
    }

    /**
     * @param mixed $object
     * @param string|int $offset
     *
     * @return void
     */
    protected function indexObject($object, string|int $offset): void
    {
        if (!$this->hasBuiltIndex()) {
            return;
        }

        $hashCode = $this->getHashCode($object);
        if ($hashCode) {
            $this->keyIndex[$hashCode] = $offset;
        }
        $this->objectIndex[spl_object_id($object)] = $offset;
    }

    /**
     * @param mixed $offset
     *
     * @return void
     */
    #[\Override]
    public function offsetUnset($offset): void
    {
        if (!isset($this->data[$offset])) {
            return;
        }
        if (is_object($this->data[$offset]) && $this->hasBuiltIndex()) {
            $object = $this->data[$offset];

            $hashCode = $this->getHashCode($object);
            if ($hashCode) {
                unset($this->keyIndex[$hashCode]);
            }
            unset($this->objectIndex[spl_object_id($object)]);
        }
        unset($this->data[$offset]);
    }

    /**
     * @param RowFormat $element
     *
     * @return void
     */
    public function removeObject($element): void
    {
        $pos = $this->search($element);
        if ($pos !== false) {
            $this->remove($pos);
        }
    }

    /**
     * @param RowFormat $value
     *
     * @return void
     */
    #[\Override]
    public function append($value): void
    {
        if (!is_object($value)) {
            parent::append($value);

            return;
        }

        $this->data[] = $value;

        if ($this->hasBuiltIndex()) {
            end($this->data);
            $pos = key($this->data);
            $this->indexObject($value, $pos);
        }
    }

    /**
     * @param mixed $offset
     * @param RowFormat $value
     *
     * @return void
     */
    #[\Override]
    public function offsetSet($offset, $value): void
    {
        if ($offset === null) {
            $this->append($value);

            return;
        }
        if (!is_object($value)) {
            parent::offsetSet($offset, $value);

            return;
        }

        $this->offsetUnset($offset);
        $this->data[$offset] = $value;

        if ($this->hasBuiltIndex()) {
            $this->indexObject($value, $offset);
        }
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function contains($element): bool
    {
        if (!is_object($element)) {
            return parent::contains($element);
        }
        if (!$this->hasBuiltIndex()) {
            $this->rebuildIndex();
        }

        if (isset($this->objectIndex[spl_object_id($element)])) {
            return true;
        }

        $hashCode = $this->getHashCode($element);

        return $hashCode && isset($this->keyIndex[$hashCode]);
    }

    /**
     * @param mixed $object
     *
     * @return string|int|null
     */
    protected function getHashCode($object): string|int|null
    {
        if (!is_object($object)) {
            return null;
        }

        if (method_exists($object, 'hashCodePk')) { // regular model, can return null
            return $object->hashCodePk();
        }
        if (method_exists($object, 'hashCode')) {
            return $object->hashCode();
        }

        return spl_object_id($object);
    }
}
