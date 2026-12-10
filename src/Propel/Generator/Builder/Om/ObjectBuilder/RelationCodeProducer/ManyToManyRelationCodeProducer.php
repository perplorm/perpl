<?php

declare(strict_types = 1);

namespace Propel\Generator\Builder\Om\ObjectBuilder\RelationCodeProducer;

use Propel\Generator\Builder\Om\ObjectBuilder;
use Propel\Generator\Builder\Util\EntityObjectClassNames;
use Propel\Generator\Model\CrossRelation;
use Propel\Generator\Model\ForeignKey;
use function array_search;
use function implode;
use function ksort;

/**
 * Produces code for cross/many-to-many relations that requires only an element
 * of the opposite table to produce entries in the middle table (in contrast to
 * cross relations where the middle table is a ternary relation or its primary
 * key contains additional non-null columns).
 */
class ManyToManyRelationCodeProducer extends AbstractManyToManyCodeProducer
{
    protected EntityObjectClassNames $targetTableNames;

    /**
     * @param \Propel\Generator\Model\CrossRelation $crossRelation
     * @param \Propel\Generator\Builder\Om\ObjectBuilder $parentBuilder
     */
    public function __construct(CrossRelation $crossRelation, ObjectBuilder $parentBuilder)
    {
        parent::__construct($crossRelation, $parentBuilder);
        $this->targetTableNames = $this->referencedClasses->useEntityObjectClassNames($this->getFkToTarget()->getForeignTable());
    }

    /**
     * @return \Propel\Generator\Model\ForeignKey
     */
    protected function getFkToTarget(): ForeignKey
    {
        return $this->crossRelation->getCrossForeignKeys()[0]; // fixed shape has only ever one fk.
    }

    /**
     * @return array{string, string}
     */
    #[\Override]
    protected function resolveObjectCollectionClassNameAndType(): array
    {
        return [
            $this->targetTableNames->useCollectionClassName(),
            $this->targetTableNames->useCollectionClassName(false),
        ];
    }

    /**
     * @param string $script
     *
     * @return void
     */
    #[\Override]
    public function addScheduledForDeletionAttribute(string &$script): void
    {
        $refFK = $this->crossRelation->getIncomingForeignKey();
        if ($refFK->isLocalPrimaryKey()) {
            return;
        }

        parent::addScheduledForDeletionAttribute($script);
    }

    /**
     * Adds the method that initializes the referrer fkey collection.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    #[\Override]
    protected function addInit(string &$script): void
    {
        $collectionClassName = $this->targetTableNames->useCollectionClassName();
        $relatedObjectClassName = $this->targetTableNames->useObjectStubClassName(false);
        $foreignTableMapName = $this->targetTableNames->useTablemapClassName();

        $script .= $this->buildInitCode($collectionClassName, $foreignTableMapName, $relatedObjectClassName);
    }

    /**
     * @param string $script
     *
     * @return void
     */
    #[\Override]
    protected function addCreateQuery(string &$script): void
    {
        // no addCreateQuery.
    }

    /**
     * Reports the names used in getters/setters created for this cross relation.
     *
     * Names should be in singular form. Used for schema validation.
     *
     * @return array<string>
     */
    #[\Override]
    public function reserveNamesForGetters(): array
    {
        $targetIdentifierSingular = $this->names->getTargetIdentifier(false);

        return [$targetIdentifierSingular];
    }

    /**
     * @param string $script
     *
     * @return void
     */
    #[\Override]
    protected function addGetters(string &$script): void
    {
        $sourceIdentifierSingular = $this->names->getSourceIdentifier(false);
        $crossRefTableName = $this->crossRelation->getMiddleTable()->getName();

        $targetIdentifierPlural = $this->names->getTargetIdentifier(true);

        $targetModelClassName = $this->getFkToTarget()->getForeignTable()->getPhpName();
        $targetQueryClassName = $this->targetTableNames->useQueryStubClassName();

        $attributeName = $this->names->getAttributeWithCollectionName();
        $attributeIsPartialName = $this->names->getAttributeIsPartialName();

        [$objectCollectionClass, $objectCollectionType] = $this->resolveObjectCollectionClassNameAndType();
        $ownModelClassName = $this->getTable()->getPhpName();

        $script .= "
    /**
     * Gets a collection of $targetModelClassName objects related by a many-to-many relationship
     * to the current object by way of the $crossRefTableName cross-reference table.
     *
     * If the \$criteria is not null, it is used to always fetch the results from the database.
     * Otherwise the results are fetched from the database the first time, then cached.
     * Next time the same method is called without \$criteria, the cached collection is returned.
     * If this $ownModelClassName is new, it will return
     * an empty collection or the current collection; the criteria is ignored on a new object.
     *
     * @param \Propel\Runtime\ActiveQuery\Criteria|null \$criteria Optional query object to filter the query
     * @param \Propel\Runtime\Connection\ConnectionInterface|null \$con Optional connection object
     *
     * @return $objectCollectionType
     */
    public function get{$targetIdentifierPlural}(?Criteria \$criteria = null, ?ConnectionInterface \$con = null): $objectCollectionClass
    {
        \$partial = \$this->{$attributeIsPartialName} && !\$this->isNew();
        if (\$this->$attributeName === null || \$criteria !== null || \$partial) {
            if (\$this->isNew()) {
                // return empty collection
                if (\$this->$attributeName === null) {
                    \$this->init{$targetIdentifierPlural}();
                }
            } else {
                \$query = $targetQueryClassName::create(null, \$criteria)
                    ->filterBy{$sourceIdentifierSingular}(\$this);
                \$$attributeName = \$query->findObjects(\$con);
                if (\$criteria !== null) {
                    return \$$attributeName;
                }

                if (\$partial && \$this->{$attributeName}) {
                    //make sure that already added objects gets added to the list of the database.
                    foreach (\$this->{$attributeName} as \$obj) {
                        if (!\${$attributeName}->contains(\$obj)) {
                            \${$attributeName}[] = \$obj;
                        }
                    }
                }

                \$this->$attributeName = \$$attributeName;
                \$this->{$attributeIsPartialName} = false;
            }
        }

        return \$this->$attributeName;
    }\n";
    }

    /**
     * @return bool
     */
    #[\Override]
    protected function setterItemIsArray(): bool
    {
        return false;
    }

    /**
     * @param string $script
     *
     * @return void
     */
    #[\Override]
    public function addDeleteScheduledItemsCode(string &$script): void
    {
        $scheduledForDeletionVarName = $this->names->getAttributeScheduledForDeletionName();
        $middleQueryClassName = $this->middleTableNames->useQueryStubClassName();

        $crossPks = $this->crossRelation->getMiddleTable()->getPrimaryKey();
        $pkGetters = $this->resolvePkGettersInOrder($crossPks);
        $inArrayIndent = "\n                    ";
        $pkArrayGetters = implode(",$inArrayIndent", $pkGetters);

        $script .= "
        if (\$this->$scheduledForDeletionVarName !== null && !\$this->{$scheduledForDeletionVarName}->isEmpty()) {
            \$pks = [];
            foreach (\$this->{$scheduledForDeletionVarName} as \$entry) {
                \$pks[] = [
                    $pkArrayGetters,
                ];
            }\n";

        $targetIdentifierPlural = $this->names->getTargetIdentifier(true);
        $targetVar = $this->names->getTargetIdentifier(false, true);

        $script .= "
            {$middleQueryClassName}::create()
                ->filterByPrimaryKeys(\$pks)
                ->delete(\$con);

            \$this->$scheduledForDeletionVarName = null;
        }

        if (\$this->coll{$targetIdentifierPlural}) {
            foreach (\$this->coll{$targetIdentifierPlural} as \${$targetVar}) {
                if (!\${$targetVar}->isDeleted() && (\${$targetVar}->isNew() || \${$targetVar}->isModified())) {
                    \${$targetVar}->save(\$con);
                }
            }
        }\n";
    }

    /**
     * @param array<\Propel\Generator\Model\Column> $crossPks
     *
     * @return array<string>
     */
    protected function resolvePkGettersInOrder(array $crossPks): array
    {
        $pkGetters = [];

        foreach ($this->crossRelation->getIncomingForeignKey()->getColumnObjectsMapping() as $reference) {
            $local = $reference['local'];
            $idx = array_search($local, $crossPks, true);

            $foreign = $reference['foreign'];
            $columnName = $foreign->getPhpName();

            $pkGetters[$idx] = "\$this->get{$columnName}()";
        }

        $crossFK = $this->crossRelation->getCrossForeignKeys()[0];
        foreach ($crossFK->getColumnObjectsMapping() as $reference) {
            $local = $reference['local'];
            $idx = array_search($local, $crossPks, true);

            $foreign = $reference['foreign'];
            $columnName = $foreign->getPhpName();

            $pkGetters[$idx] = "\$entry->get{$columnName}()";
        }
        ksort($pkGetters);

        return $pkGetters;
    }

    /**
     * @return string
     */
    #[\Override]
    protected function buildAdditionalCountMethods(): string
    {
        return '';
    }

    /**
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    #[\Override]
    protected function buildDoAdd(string &$script): void
    {
        $this->referencedClasses->registerFunction('assert');
        $middleTableModelClass = $this->middleTableNames->useObjectStubClassName(true, 'Child');

        $middleTableIdentifierSingular = $this->names->getMiddleTableIdentifier(false);
        $middleTableObject = '$' . $this->crossRelation->getMiddleTable()->getCamelCaseName();

        [$parameterDeclaration, $_, $phpDoc] = $this->signature->buildFullSignature();
        $targetGetterParameters = $this->signature->buildFunctionParameterVariables(['fkToIgnore' => $this->getFkToTarget()]);

        $targetIdentifierSingular = $this->names->getTargetIdentifier(false);
        $targetObject = '$' . $this->names->getTargetIdentifier(false, true);

        $ownIdentifierSingular = $this->names->getSourceIdentifier(false);
        $ownIdentifierPlural = $this->names->getSourceIdentifier(true);
        $ownStubClassName = $this->builder->getObjectClassName();

        $script .= "
    /**{$phpDoc}
     *
     * @return void
     */
    protected function doAdd{$targetIdentifierSingular}($parameterDeclaration): void
    {
        {$middleTableObject} = new $middleTableModelClass();
        {$middleTableObject}->set{$targetIdentifierSingular}($targetObject);
        assert(\$this instanceof $ownStubClassName);
        {$middleTableObject}->set{$ownIdentifierSingular}(\$this);

        \$this->add{$middleTableIdentifierSingular}($middleTableObject);

        // set the back reference to this object directly as using provided method either results
        // in endless loop or in multiple relations
        if (!{$targetObject}->is{$ownIdentifierPlural}Loaded()) {
            {$targetObject}->init{$ownIdentifierPlural}();
            {$targetObject}->get{$ownIdentifierPlural}($targetGetterParameters)->push(\$this);
        } elseif (!{$targetObject}->get{$ownIdentifierPlural}($targetGetterParameters)->contains(\$this)) {
            {$targetObject}->get{$ownIdentifierPlural}($targetGetterParameters)->push(\$this);
        }
    }\n";
    }
}
