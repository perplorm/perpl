<?php

declare(strict_types = 1);

namespace Propel\Generator\Builder\Om;

use Exception;
use PDO;
use Propel\Generator\Builder\Om\ObjectBuilder\ColumnTypes\ColumnCodeProducer;
use Propel\Generator\Builder\Om\ObjectBuilder\ColumnTypes\ColumnCodeProducerFactory;
use Propel\Generator\Builder\Om\ObjectBuilder\ColumnTypes\LazyLoadColumnCodeProducer;
use Propel\Generator\Builder\Om\ObjectBuilder\RelationCodeProducer\AbstractIncomingRelationCode;
use Propel\Generator\Builder\Om\ObjectBuilder\RelationCodeProducer\AbstractManyToManyCodeProducer;
use Propel\Generator\Builder\Om\ObjectBuilder\RelationCodeProducer\FkRelationCodeProducer;
use Propel\Generator\Config\AbstractGeneratorConfig;
use Propel\Generator\Exception\EngineException;
use Propel\Generator\Model\Column;
use Propel\Generator\Model\Datatype\ColumnType;
use Propel\Generator\Model\ForeignKey;
use Propel\Generator\Model\IdMethod;
use Propel\Generator\Model\Inheritance;
use Propel\Generator\Model\Table;
use Propel\Generator\Platform\MssqlPlatform;
use Propel\Runtime\ActiveQuery\ColumnResolver\ColumnExpression\LocalColumnExpression;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\FilterExpression\FilterCollector;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Propel\Runtime\ActiveRecord\MutableActiveRecordInterface;
use Propel\Runtime\Collection\ObjectCombinationCollection;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\BadMethodCallException;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Parser\AbstractParser;
use Propel\Runtime\Perpl;
use function addcslashes;
use function addslashes;
use function array_all;
use function array_any;
use function array_filter;
use function array_find;
use function array_intersect;
use function array_map;
use function array_values;
use function count;
use function implode;
use function in_array;
use function lcfirst;
use function reset;
use function sprintf;
use function strpos;
use function strrpos;
use function strtoupper;
use function var_export;

/**
 * Generates a base Object class for user object model (OM).
 *
 * This class produces the base object class (e.g. BaseMyTable) which contains
 * all the custom-built accessor and setter methods.
 */
class ObjectBuilder extends AbstractObjectBuilder
{
    /**
     * @var \Propel\Generator\Builder\Om\BuilderType|null
     */
    public const BUILDER_TYPE = BuilderType::ObjectBase;

    /**
     * @var array<\Propel\Generator\Builder\Om\ObjectBuilder\ColumnTypes\ColumnCodeProducer>
     */
    protected array $columnCodeProducers = [];

    /**
     * @var array<\Propel\Generator\Builder\Om\ObjectBuilder\RelationCodeProducer\FkRelationCodeProducer>
     */
    protected array $fkRelationCodeProducers = [];

    /**
     * @var array<\Propel\Generator\Builder\Om\ObjectBuilder\RelationCodeProducer\AbstractIncomingRelationCode>
     */
    protected array $incomingRelationCodeProducers = [];

    /**
     * @var array<\Propel\Generator\Builder\Om\ObjectBuilder\RelationCodeProducer\AbstractManyToManyCodeProducer>
     */
    protected array $crossRelationCodeProducers = [];

    /**
     * @param \Propel\Generator\Model\Table $table
     */
    public function __construct(Table $table)
    {
        parent::__construct($table);
    }

    /**
     * @param \Propel\Generator\Model\Table $table
     * @param \Propel\Generator\Config\AbstractGeneratorConfig|null $generatorConfig
     *
     * @return void
     */
    #[\Override]
    protected function init(Table $table, ?AbstractGeneratorConfig $generatorConfig): void
    {
        $this->columnCodeProducers = [];
        $this->fkRelationCodeProducers = [];
        $this->incomingRelationCodeProducers = [];
        $this->crossRelationCodeProducers = [];

        parent::init($table, $generatorConfig);
    }

    /**
     * @param \Propel\Generator\Model\Table $table
     * @param \Propel\Generator\Config\AbstractGeneratorConfig $generatorConfig
     *
     * @return void
     */
    #[\Override()]
    protected function onGeneratorConfigAvailable(Table $table, AbstractGeneratorConfig $generatorConfig): void
    {
        parent::onGeneratorConfigAvailable($table, $generatorConfig);

        foreach ($table->getColumns() as $column) {
            $this->columnCodeProducers[] = ColumnCodeProducerFactory::create($column, $this);
        }

        foreach ($table->getForeignKeys() as $fk) {
            $this->fkRelationCodeProducers[] = new FkRelationCodeProducer($fk, $this);
        }

        foreach ($table->getReferrers() as $fk) {
            $this->incomingRelationCodeProducers[] = AbstractIncomingRelationCode::create($fk, $this);
        }

        foreach ($table->getCrossRelations() as $crossFk) {
            $this->crossRelationCodeProducers[] = AbstractManyToManyCodeProducer::create($crossFk, $this);
        }
    }

    /**
     * Returns the package for the base object classes.
     *
     * @return string
     */
    #[\Override]
    public function getPackage(): string
    {
        return parent::getPackage() . '.Base';
    }

    /**
     * Returns the namespace for the base class.
     *
     * @see \Propel\Generator\Builder\Om\AbstractOMBuilder::getNamespace()
     *
     * @return string|null
     */
    #[\Override]
    public function getNamespace(): ?string
    {
        $namespace = parent::getNamespace();

        return $namespace ? "$namespace\\Base" : 'Base';
    }

    /**
     * Returns default key type.
     *
     * If not presented in configuration default will be 'TYPE_PHPNAME'
     *
     * @return string
     */
    public function getDefaultKeyType(): string
    {
        $defaultKeyType = $this->getBuildPropertyString('generator.objectModel.defaultKeyType') ?: 'phpName';

        return 'TYPE_' . strtoupper($defaultKeyType);
    }

    /**
     * Returns the name of the current class being built.
     *
     * @return string
     */
    #[\Override]
    public function getUnprefixedClassName(): string
    {
        return $this->getStubObjectBuilder()->getUnprefixedClassName();
    }

    /**
     * Validates the current table to make sure that it won't result in
     * generated code that will not parse.
     *
     * This method may emit warnings for code which may cause problems
     * and will throw exceptions for errors that will definitely cause
     * problems.
     *
     * @throws \Propel\Generator\Exception\EngineException
     *
     * @return void
     */
    #[\Override]
    protected function validateModel(): void
    {
        parent::validateModel();

        $table = $this->getTable();

        // Check to see whether any generated foreign key names
        // will conflict with column names.

        $columnNames = [];
        $relationIdentifiers = [];

        foreach ($table->getColumns() as $col) {
            $columnNames[] = $col->getPhpName();
        }

        foreach ($table->getForeignKeys() as $fk) {
            $relationIdentifiers[] = $fk->getIdentifier();
        }

        foreach ($table->getReferrers() as $fk) {
            $relationIdentifiers[] = $fk->getIdentifierReversed();
        }

        $intersect = array_intersect($columnNames, $relationIdentifiers);
        if ($intersect) {
            throw new EngineException('One or more of your column names for [' . $table->getName() . '] table conflict with foreign key names (' . implode(', ', $intersect) . ')');
        }

        // Check foreign keys to see if there are any foreign keys that
        // are also matched with an inversed referencing foreign key
        // (this is currently unsupported behavior)
        // see: http://propel.phpdb.org/trac/ticket/549

        foreach ($table->getForeignKeys() as $fk) {
            if ($fk->isMatchedByInverseFK()) {
                throw new EngineException(sprintf('The 1:1 relationship expressed by foreign key %s is defined in both directions; Propel does not currently support this (if you must have both foreign key constraints, consider adding this constraint with a custom SQL file.)', $fk->getName()));
            }
        }

        // check names from cross relations
        foreach ($this->crossRelationCodeProducers as $crossRelationProducer) {
            $reservedNames = $crossRelationProducer->reserveNamesForGetters();
            foreach ($reservedNames as $crossRelationName) {
                if (in_array($crossRelationName, $columnNames)) {
                    $message = "Cross relation on table '{$table->getName()}' uses names which conflict with a column defined in the table.\n"
                        . " - Column name: '{$crossRelationName}'\n - {$crossRelationProducer->getCrossRelation()->__toString()}\n"
                        . 'You can rename the cross relation by setting a `phpName` attribute on the foreign key between middle table and target table.';

                    throw new EngineException($message);
                }
                if (in_array($crossRelationName, $relationIdentifiers)) {
                    $message = "Cross relation on table '{$table->getName()}' uses names which conflict with a relation to or from this table.\n"
                        . " - Foreign key name: '{$crossRelationName}'\n - {$crossRelationProducer->getCrossRelation()->__toString()}\n"
                        . 'You can rename the cross relation by setting a `phpName` attribute on the foreign key between middle table and target table.';

                    throw new EngineException($message);
                }
            }
        }
    }

    /**
     * Return the parent class name, or null.
     *
     * @return string|null
     */
    protected function getParentClass(): ?string
    {
        return $this->getBehaviorContent('parentClass')
            ?? ClassTools::classname($this->getBaseClass());
    }

    /**
     * Adds class phpdoc comment and opening of class.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    #[\Override]
    protected function addClassOpen(string &$script): void
    {
        $table = $this->getTable();
        $tableName = $table->getName();
        $tableDesc = $table->getDescription();

        $parentClass = $this->getParentClass();
        if ($parentClass !== null) {
            $parentClass = ' extends ' . $parentClass;
        }
        $interface = $this->getInterface();
        if ($interface) {
            if ($interface !== ClassTools::classname($interface)) {
                $this->declareClass($interface);
            } else {
                $this->declareClassFromBuilder($this->getInterfaceBuilder());
            }
        }

        if ($this->getBuildProperty('generator.objectModel.addClassLevelComment')) {
            $script .= "
/**
 * Base class that represents a row from the '$tableName' table.";

            if ($tableDesc) {
                $script .= "
 *
 * $tableDesc";
            }

            $timeStampBlock = $this->generateTimestampBlock();
            $script .= "{$timeStampBlock}
 *
 * @phpstan-consistent-constructor
 */";
        }

        $interfaces = $this->declareClasses(...array_filter([
            ActiveRecordInterface::class,
            $this->isAddGenericMutators() ? MutableActiveRecordInterface::class : null,
        ]));
        $interfacesCsv = implode(', ', $interfaces);

        $script .= "
abstract class {$this->getUnqualifiedClassName()}$parentClass implements $interfacesCsv";

        if ($interface) {
            $script .= ', Child' . ClassTools::classname($interface);
        }

        $script .= "
{";
    }

    /**
     * Specifies the methods that are added as part of the basic OM class.
     * This can be overridden by subclasses that wish to add more methods.
     *
     * @see \Propel\Generator\Builder\Om\AbstractOMBuilder::addClassBody()
     *
     * @param string $script
     *
     * @return void
     */
    #[\Override]
    protected function addClassBody(string &$script): void
    {
        $this->declareClassFromBuilder($this->getStubObjectBuilder());
        $this->declareClassFromBuilder($this->getStubQueryBuilder());
        $this->declareClassFromBuilder($this->getTableMapBuilder());

        $this->declareClasses(
            AbstractParser::class,
            BadMethodCallException::class,
            ConnectionInterface::class,
            Criteria::class,
            Exception::class,
            LocalColumnExpression::class,
            ModelCriteria::class,
            ObjectCombinationCollection::class,
            PDO::class,
            Perpl::class,
            PropelException::class,
            TableMap::class,
        );

        $baseClass = $this->getBaseClass();
        if ($baseClass && strrpos($baseClass, '\\') !== false) {
            $this->declareClasses($baseClass);
        }

        $table = $this->getTable();

        $additionalModelClasses = $table->getAdditionalModelClassImports();
        if ($additionalModelClasses) {
            $this->declareClasses(...$additionalModelClasses);
        }

        if (!$table->isAlias()) {
            $this->addConstants($script);
            $this->addAttributes($script);
        }

        foreach ($this->crossRelationCodeProducers as $producer) {
            $producer->addScheduledForDeletionAttribute($script);
        }
        foreach ($this->incomingRelationCodeProducers as $producer) {
            $producer->addScheduledForDeletionAttribute($script);
        }

        if ($this->hasDefaultValues()) {
            $this->addApplyDefaultValues($script);
        }
        $this->addConstructor($script);

        $this->addBaseObjectMethods($script);

        foreach ($this->columnCodeProducers as $producer) {
            $producer->addAccessor($script);
            $producer->addMutator($script);
        }

        if (array_any($table->getColumns(), fn (Column $column) => $column->isLobType())) {
            $this->addWriteResource($script);
        }

        $this->addHasOnlyDefaultValues($script);

        $this->addHydrate($script);
        $this->addEnsureConsistency($script);

        if (!$table->isReadOnly()) {
            $this->addManipulationMethods($script);
        }

        if ($this->isAddGenericAccessors()) {
            $this->addGetByName($script);
            $this->addGetByPosition($script);
            $this->addToArray($script);
        }

        if ($this->isAddGenericMutators()) {
            $this->addSetByName($script);
            $this->addSetByPosition($script);
            $this->addFromArray($script);
            $this->addImportFrom($script);
        }

        $this->addBuildCriteria($script);
        $this->addBuildPkeyCriteria($script);
        $this->addHashCode($script);
        $this->addGetPrimaryKey($script);
        $this->addSetPrimaryKey($script);
        $this->addIsPrimaryKeyNull($script);

        $this->addCopy($script);

        foreach ($this->fkRelationCodeProducers as $producer) {
            $producer->addMethods($script);
        }

        AbstractIncomingRelationCode::addInitRelations($script, $table->getReferrers(), $this->getPluralizer());
        foreach ($this->incomingRelationCodeProducers as $producer) {
            $producer->addMethods($script);
        }

        foreach ($this->crossRelationCodeProducers as $producer) {
            $producer->addMethods($script);
        }

        $this->addClear($script);
        $this->addClearAllReferences($script);

        $this->addPrimaryString($script);

        $this->addCreateFromFilter($script);

        if (array_any($table->getColumns(), fn (Column $column) => $column->getColumnType() === ColumnType::ARRAY)) {
            $this->addArraySerializationMethods($script);
        }

        // apply behaviors
        $this->applyBehaviorModifier('objectMethods', $script, '    ');

        if ($this->getBuildProperty('generator.objectModel.addHooks')) {
            $this->addHookMethods($script);
        }

        $this->addMagicCall($script);
    }

    /**
     * Closes class.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    #[\Override]
    protected function addClassClose(string &$script): void
    {
        $script .= "}\n";
        $this->applyBehaviorModifier('objectFilter', $script, '');
    }

    /**
     * Adds any constants to the class.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addConstants(string &$script): void
    {
        $script .= "
    /**
     * TableMap class name
     *
     * @var string
     */
    public const TABLE_MAP = '" . addslashes($this->getTableMapBuilder()->getFullyQualifiedClassName()) . "';";
    }

    /**
     * Adds class attributes.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addAttributes(string &$script): void
    {
        $script .= "\n" . $this->renderLocalTemplate('attributesTemplate');

        foreach ($this->columnCodeProducers as $producer) {
            $producer->addColumnAttributes($script);
        }

        foreach ($this->fkRelationCodeProducers as $producer) {
            $producer->addAttributes($script);
        }

        foreach ($this->incomingRelationCodeProducers as $producer) {
            $producer->addAttributes($script);
        }

        foreach ($this->crossRelationCodeProducers as $producer) {
            $producer->addAttributes($script);
        }

        $this->addAlreadyInSaveAttribute($script);

        // apply behaviors
        $this->applyBehaviorModifier('objectAttributes', $script, '    ');
    }

    /**
     * Adds the constructor for this object.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addConstructor(string &$script): void
    {
        $this->addConstructorComment($script);
        $this->addConstructorOpen($script);
        $this->addConstructorBody($script);
        $this->addConstructorClose($script);
    }

    /**
     * Adds the comment for the constructor
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addConstructorComment(string &$script): void
    {
        $script .= "
    /**
     * Initializes internal state of " . $this->getQualifiedClassName() . ' object.';
        if ($this->hasDefaultValues()) {
            $script .= "
     *
     * @see static::applyDefaultValues()";
        }
        $script .= "
     */";
    }

    /**
     * Adds the function declaration for the constructor.
     *
     * @param string $script
     *
     * @return void
     */
    protected function addConstructorOpen(string &$script): void
    {
        $script .= "
    public function __construct()
    {";
    }

    /**
     * Adds the function body for the constructor.
     *
     * @param string $script
     *
     * @return void
     */
    protected function addConstructorBody(string &$script): void
    {
        if ($this->getParentClass() !== null) {
            $script .= "
        parent::__construct();";
        }
        if ($this->hasDefaultValues()) {
            $script .= "
        \$this->applyDefaultValues();";
        }

        $setClassKeyExpression = $this->getSetupClassKeyStatement();
            $script .= !$setClassKeyExpression ? '' : "
        $setClassKeyExpression;";
    }

    /**
     * @return string|null
     */
    protected function getSetupClassKeyStatement(): string|null
    {
        $inheritances = $this->getTable()->getClassKeyColumn()?->getInheritanceConfigurations() ?? [];
        $mainClassInheritance = array_find($inheritances, fn (Inheritance $i) => !$i->getParentClassIdentifier());

        return $mainClassInheritance
            ? $this->getObjectInheritanceStubBuilder($mainClassInheritance)->buildSetClassKeyExpression()
            : null;
    }

    /**
     * Adds the function close for the constructor.
     *
     * @param string $script
     *
     * @return void
     */
    protected function addConstructorClose(string &$script): void
    {
        $script .= "
    }\n";
    }

    /**
     * Adds the base object functions.
     *
     * @param string $script
     *
     * @return void
     */
    protected function addBaseObjectMethods(string &$script): void
    {
        $this->declareClasses(
            'ReflectionClass',
            'ReflectionProperty',
        );
        $this->declareGlobalFunction('array_diff', 'array_key_exists', 'array_keys');
        $hasArrayKey = count($this->getTable()->getPrimaryKey()) > 1;
        if ($hasArrayKey) {
            $this->declareGlobalFunction('array_all');
        }

        $script .= $this->renderLocalTemplate('methodsTemplate', [
            'className' => $this->getUnqualifiedClassName(),
            'hasArrayKey' => $hasArrayKey,
            'hasFks' => $this->getTable()->hasRelations(),
        ]);
    }

    /**
     * Adds the base object hook functions.
     *
     * @param string $script
     *
     * @return void
     */
    protected function addHookMethods(string &$script): void
    {
        $hooks = [];
        foreach (['pre', 'post'] as $hook) {
            foreach (['Insert', 'Update', 'Save', 'Delete'] as $action) {
                $hooks[$hook . $action] = strpos($script, 'function ' . $hook . $action . '(') === false;
            }
        }

        /** @var string|null $className */
        $className = ClassTools::classname($this->getBaseClass());
        $hooks['hasBaseClass'] = $this->getBehaviorContent('parentClass') !== null || $className !== null;

        $script .= $this->renderLocalTemplate('methodHookTemplate', $hooks);
    }

    /**
     * Adds the applyDefaults() method, which is called from the constructor.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addApplyDefaultValues(string &$script): void
    {
        $this->addApplyDefaultValuesComment($script);
        $this->addApplyDefaultValuesOpen($script);
        $this->addApplyDefaultValuesBody($script);
        $this->addApplyDefaultValuesClose($script);
    }

    /**
     * Adds the comment for the applyDefaults method.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addApplyDefaultValuesComment(string &$script): void
    {
        $script .= "
    /**
     * Applies default values to this object.
     * This method should be called from the object's constructor (or
     * equivalent initialization method).
     *
     * @see __construct()
     *
     * @return void
     */";
    }

    /**
     * Adds the function declaration for the applyDefaults method.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addApplyDefaultValuesOpen(string &$script): void
    {
        $script .= "
    public function applyDefaultValues(): void
    {";
    }

    /**
     * Adds the function body of the applyDefault method.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addApplyDefaultValuesBody(string &$script): void
    {
        foreach ($this->columnCodeProducers as $columnCodeProducer) {
            $isValueType = $columnCodeProducer->getColumn()->getDefaultValue()?->isValueType();
            if (!$isValueType) {
                continue;
            }

            $script .= $columnCodeProducer->getApplyDefaultValueStatement();
        }
    }

    /**
     * Adds the function close for the applyDefaults method.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addApplyDefaultValuesClose(string &$script): void
    {
        $script .= "
    }\n";
    }

    /**
     * Adds the hasOnlyDefaultValues() method.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addHasOnlyDefaultValues(string &$script): void
    {
        $defaultValueCodeProducers = array_filter($this->columnCodeProducers, fn (ColumnCodeProducer $producer) => (bool)$producer->getColumn()->getDefaultValue()?->isValueType());
        $checkStatements = array_map(fn (ColumnCodeProducer $p) => $p->getIsDefaultValueStatement(), $defaultValueCodeProducers);
        $checksConjunction = implode("\n            && ", $checkStatements) ?: 'true';

        $script .= "
    /**
     * Indicates whether the columns in this object are only set to default values.
     *
     * This method can be used in conjunction with isModified() to indicate whether an object is both
     * modified _and_ has some values set which are non-default.
     *
     * @return bool Whether the columns in this object are only been set with default values.
     */
    public function hasOnlyDefaultValues(): bool
    {
        return $checksConjunction;
    }\n";
    }

    /**
     * Adds the hydrate() method, which sets attributes of the object based on a ResultSet.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addHydrate(string &$script): void
    {
        $this->addHydrateComment($script);
        $this->addHydrateOpen($script);
        $this->addHydrateBody($script);
        $this->addHydrateClose($script);
    }

    /**
     * Adds the comment for the hydrate method
     *
     * @see addHydrate()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addHydrateComment(string &$script): void
    {
        $script .= "
    /**
     * Hydrates (populates) the object variables with values from the database resultset.
     *
     * An offset (0-based \"start column\") is specified so that objects can be hydrated
     * with a subset of the columns in the resultset rows. This is needed, for example,
     * for results of JOIN queries where the resultset row includes columns from two or
     * more tables.
     *
     * @param array \$row The row returned by DataFetcher->fetch().
     * @param int \$startcol 0-based offset column which indicates which resultset column to start with.
     * @param bool \$rehydrate Whether this object is being re-hydrated from the database.
     * @param string \$indexType The index type of \$row. Mostly DataFetcher->getIndexType().
                                  One of the class type constants TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME
     *                            TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_NUM.
     *
     * @throws \Propel\Runtime\Exception\PropelException - Any caught Exception will be rewrapped as a PropelException.
     *
     * @return int next starting column
     */";
    }

    /**
     * Adds the function declaration for the hydrate method
     *
     * @see addHydrate()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addHydrateOpen(string &$script): void
    {
        $script .= "
    public function hydrate(array \$row, int \$startcol = 0, bool \$rehydrate = false, string \$indexType = TableMap::TYPE_NUM): int
    {";
    }

    /**
     * Adds the function body for the hydrate method
     *
     * @see addHydrate()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addHydrateBody(string &$script): void
    {
        $tableMapClassName = $this->getTableMapClassName();

        $script .= "
        try {
            \$useNumericIndex = \$indexType === TableMap::TYPE_NUM;";

        $rowOffset = 0;
        foreach ($this->columnCodeProducers as $columnCodeProducer) {
            $col = $columnCodeProducer->getColumn();
            if ($col->isLazyLoad()) {
                continue;
            }
            $columnPhpName = $col->getPhpName();
            $varName = '$' . lcfirst($columnPhpName) . 'Value';

            $script .= "\n
            \$rowIndex = \$useNumericIndex ? \$startcol + $rowOffset : $tableMapClassName::translateFieldName('$columnPhpName', TableMap::TYPE_PHPNAME, \$indexType);
            $varName = \$row[\$rowIndex];";

            $script .= $columnCodeProducer->getHydrateStatement($varName);

            $rowOffset++;
        }

        if ($this->getBuildProperty('generator.objectModel.addSaveMethod')) {
            $script .= "

            \$this->resetModified();";
        }

        $script .= "
            \$this->setNew(false);

            if (\$rehydrate) {
                \$this->ensureConsistency();
            }\n";

        $this->applyBehaviorModifier('postHydrate', $script, '            ');

        $ownClassName = $this->getStubObjectBuilder()->getClassName();
        $script .= "
            return \$startcol + $rowOffset;
        } catch (Exception \$e) {
            throw new PropelException('Error populating $ownClassName object', 0, \$e);
        }";
    }

    /**
     * Adds the function close for the hydrate method
     *
     * @see addHydrate()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addHydrateClose(string &$script): void
    {
        $script .= "
    }\n";
    }

    /**
     * Adds the buildPkeyCriteria method
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addBuildPkeyCriteria(string &$script): void
    {
        $this->declareClass('Propel\\Runtime\\Exception\\LogicException');

        $this->addBuildPkeyCriteriaComment($script);
        $this->addBuildPkeyCriteriaOpen($script);
        $this->addBuildPkeyCriteriaBody($script);
        $this->addBuildPkeyCriteriaClose($script);
    }

    /**
     * Adds the comment for the buildPkeyCriteria method
     *
     * @see addBuildPkeyCriteria()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addBuildPkeyCriteriaComment(string &$script): void
    {
        $throwsDeclaration = $this->getTable()->getPrimaryKey() ? '' : "
     *
     * @throws LogicException if no primary key is defined";
        $script .= "
    /**
     * Builds a Criteria object containing the primary key for this object.
     *
     * Unlike buildCriteria() this method includes the primary key values regardless
     * of whether they have been modified.{$throwsDeclaration}
     *
     * @return \Propel\Runtime\ActiveQuery\Criteria The Criteria object containing value(s) for primary key(s).
     */";
    }

    /**
     * Adds the function declaration for the buildPkeyCriteria method
     *
     * @see addBuildPkeyCriteria()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addBuildPkeyCriteriaOpen(string &$script): void
    {
        $script .= "
    public function buildPkeyCriteria(): Criteria
    {";
    }

    /**
     * Adds the function body for the buildPkeyCriteria method
     *
     * @see addBuildPkeyCriteria()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addBuildPkeyCriteriaBody(string &$script): void
    {
        if (!$this->getTable()->getPrimaryKey()) {
            $script .= "
        throw new LogicException('The {$this->getObjectName()} object has no primary key');";

            return;
        }

        $script .= "
        \$tableMap = {$this->getTableMapClass()}::getTableMap();
        \$query = " . $this->getQueryClassName() . '::create();';
        foreach ($this->getTable()->getPrimaryKey() as $column) {
            $dataAccessExpression = '$this->' . $column->getLowercasedName();
            if ($column->getColumnType() === ColumnType::UUID_BINARY) {
                $uuidSwapFlag = $this->getUuidSwapFlagLiteral();
                $dataAccessExpression = "UuidConverter::uuidToBin($dataAccessExpression, $uuidSwapFlag)";
            }
            $columnName = $column->getName();
            $script .= "
        \${$columnName}Column = new LocalColumnExpression(\$query, \$tableMap->getName(), \$tableMap->getColumn('$columnName'));
        \$query->addAnd(\${$columnName}Column, $dataAccessExpression);";
        }
    }

    /**
     * Adds the function close for the buildPkeyCriteria method
     *
     * @see addBuildPkeyCriteria()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addBuildPkeyCriteriaClose(string &$script): void
    {
        $script .= "

        return \$query;
    }\n";
    }

    /**
     * Adds the buildCriteria method
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addBuildCriteria(string &$script): void
    {
        $this->addBuildCriteriaComment($script);
        $this->addBuildCriteriaOpen($script);
        $this->addBuildCriteriaBody($script);
        $this->addBuildCriteriaClose($script);
    }

    /**
     * Adds comment for the buildCriteria method
     *
     * @see addBuildCriteria()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addBuildCriteriaComment(string &$script): void
    {
        $script .= "
    /**
     * Build a Criteria object containing the values of all modified columns in this object.
     *
     * @return \Propel\Runtime\ActiveQuery\Criteria The Criteria object containing all modified values.
     */";
    }

    /**
     * Adds the function declaration of the buildCriteria method
     *
     * @see addBuildCriteria()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addBuildCriteriaOpen(string &$script): void
    {
        $script .= "
    public function buildCriteria(): Criteria
    {";
    }

    /**
     * Adds the function body of the buildCriteria method
     *
     * @see addBuildCriteria()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addBuildCriteriaBody(string &$script): void
    {
        $script .= "
        \$tableMap = {$this->getTableMapClass()}::getTableMap();
        \$criteria = new Criteria(" . $this->getTableMapClass() . "::DATABASE_NAME);\n";

        foreach ($this->columnCodeProducers as $columnCodeProducer) {
            $col = $columnCodeProducer->getColumn();
            $accessValueStatement = $columnCodeProducer->getAccessValueStatement();
            $columnConstant = $this->getColumnConstant($col);
            $columnName = $col->getName();
            $script .= "
        if (\$this->isColumnModified($columnConstant)) {
            \$criteria->setUpdateValue(\$tableMap->getColumn('$columnName'), $accessValueStatement);
        }";
        }
    }

    /**
     * Adds the function close of the buildCriteria method
     *
     * @see addBuildCriteria()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addBuildCriteriaClose(string &$script): void
    {
        $script .= "

        return \$criteria;
    }\n";
    }

    /**
     * Adds the toArray method
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addToArray(string &$script): void
    {
        $fks = $this->getTable()->getForeignKeys();
        $referrers = $this->getTable()->getReferrers();
        $hasFks = $this->getTable()->hasRelations();
        $objectClassName = $this->getUnqualifiedClassName();
        $defaultKeyType = $this->getDefaultKeyType();
        $tableMapClassName = $this->getTableMapClassName();
        $fkParam = $hasFks ? ',
        bool $includeForeignObjects = false' : '';

        $script .= "
    /**
     * Exports the object as an array.
     *
     * You can specify the key type of the array by passing one of the class
     * type constants.
     *
     * @param string \$keyType (optional) One of the class type constants TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME,
     *                    TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_NUM.
     *                    Defaults to TableMap::$defaultKeyType.
     * @param bool \$includeLazyLoadColumns (optional) Whether to include lazy loaded columns. Defaults to TRUE.
     * @param array<string, array<string|bool>> \$alreadyDumpedObjects List of objects to skip to avoid recursion";
        if ($hasFks) {
            $script .= "
     * @param bool \$includeForeignObjects (optional) Whether to include hydrated related objects. Default to FALSE.";
        }
        $script .= "
     *
     * @return array<mixed> An associative array containing the field names (as keys) and field values
     */
    public function toArray(
        string \$keyType = TableMap::$defaultKeyType,
        bool \$includeLazyLoadColumns = true,
        array \$alreadyDumpedObjects = []{$fkParam}
    ): array {
        \$hashCode = \$this->hashCode();
        if (isset(\$alreadyDumpedObjects['$objectClassName'][\$hashCode])) {
            return ['*RECURSION*'];
        }
        \$alreadyDumpedObjects['$objectClassName'][\$hashCode] = true;
        \$keys = $tableMapClassName::getFieldNames(\$keyType);
        \$result = [";

        foreach ($this->getTable()->getColumns() as $num => $col) {
            $columnName = $col->getPhpName();
            $getter = match (true) {
                $col->isLazyLoad() => "(\$includeLazyLoadColumns) ? \$this->get{$columnName}() : null",
                $col->isTemporalType() => "\$this->get{$columnName}('" . $this->getPlatformOrFail()->getTemporalFormatter($col) . "')",
                default => "\$this->get{$columnName}()",
            };

            $script .= "
            \$keys[$num] => $getter,";
        }

        $script .= "
        ];

        foreach (\$this->virtualColumns as \$key => \$virtualColumn) {
            \$result[\$key] = \$virtualColumn;
        }\n";

        if ($hasFks) {
            $script .= "
        if (\$includeForeignObjects) {";
            foreach ($fks as $fk) {
                $attributeName = $this->getFKVarName($fk);
                $script .= "
            if (\$this->{$attributeName} !== null) {
                \$key = {$this->addToArrayKeyLookUp($fk->getPhpName(), $fk->getForeignTable(), false, '                ')}
                \$result[\$key] = \$this->{$attributeName}->toArray(\$keyType, \$includeLazyLoadColumns, \$alreadyDumpedObjects, true);
            }";
            }
            foreach ($referrers as $fk) {
                if ($fk->isLocalPrimaryKey()) {
                    $script .= "
            if (\$this->" . $this->getPKRefFKVarName($fk) . " !== null) {
                \$key = {$this->addToArrayKeyLookUp($fk->getRefPhpName(), $fk->getTable(), false, '                ')}
                \$result[\$key] = \$this->" . $this->getPKRefFKVarName($fk) . "->toArray(\$keyType, \$includeLazyLoadColumns, \$alreadyDumpedObjects, true);
            }";
                } else {
                    $script .= "
            if (\$this->" . $this->getRefFKCollVarName($fk) . " !== null) {
                \$key = {$this->addToArrayKeyLookUp($fk->getRefPhpName(), $fk->getTable(), true, '                ')}
                \$result[\$key] = \$this->" . $this->getRefFKCollVarName($fk) . "->toArray(null, false, \$keyType, \$includeLazyLoadColumns, \$alreadyDumpedObjects);
            }";
                }
            }
            $script .= "
        }\n";
        }
        $script .= "
        return \$result;
    }\n";
    }

    // addToArray()


    /**
     * Adds the switch-statement for looking up the array-key name for toArray
     *
     * @see toArray
     *
     * @param string|null $phpName
     * @param \Propel\Generator\Model\Table $table
     * @param bool $plural
     * @param string $indent
     *
     * @return string
     */
    public function addToArrayKeyLookUp(?string $phpName, Table $table, bool $plural, string $indent): string
    {
        if (!$phpName) {
            $phpName = $table->getPhpName();
        }

        $camelCaseName = $table->getCamelCaseName();
        $fieldName = $table->getName();

        if ($plural) {
            $phpName = $this->nameProducer->toPluralName($phpName);
            $camelCaseName = $this->nameProducer->toPluralName($camelCaseName);
            $fieldName = $this->nameProducer->toPluralName($fieldName);
        }

        return "match (\$keyType) {
$indent     TableMap::TYPE_CAMELNAME => '{$camelCaseName}',
$indent     TableMap::TYPE_FIELDNAME => '{$fieldName}',
$indent     default => '{$phpName}',
$indent};";
    }

    /**
     * Adds the getByName method
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addGetByName(string &$script): void
    {
        $defaultKeyType = $this->getDefaultKeyType();
        $tableMapClassName = $this->getTableMapClassName();
        $script .= "
    /**
     * Retrieves a field from the object by name passed in as a string.
     *
     * @param string \$name name
     * @param string \$type The type of fieldname the \$name is of:
     *                     one of the class type constants TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME
     *                     TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_NUM.
     *                     Defaults to TableMap::$defaultKeyType.
     *
     * @return mixed Value of field.
     */
    public function getByName(string \$name, string \$type = TableMap::$defaultKeyType)
    {
        /** @var int \$pos */
        \$pos = {$tableMapClassName}::translateFieldName(\$name, \$type, TableMap::TYPE_NUM);

        return \$this->getByPosition(\$pos);
    }\n";
    }

    /**
     * Adds the getByPosition method
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addGetByPosition(string &$script): void
    {
        $table = $this->getTable();
        $columnNames = array_values(array_map(fn ($col) => $col->getPhpName(), $table->getColumns()));
        $script .= "
    /**
     * Retrieves a field from the object by Position as specified in the xml schema.
     * Zero-based.
     *
     * @param int \$pos Position in XML schema
     *
     * @return mixed Value of field at \$pos
     */
    public function getByPosition(int \$pos)
    {
        return match (\$pos) {";
        foreach ($columnNames as $i => $columnName) {
            $script .= "
            $i => \$this->get$columnName(),";
        }
        $script .= "
            default => null
        };
    }\n";
    }

    /**
     * @param string $script
     *
     * @return void
     */
    protected function addSetByName(string &$script): void
    {
        $defaultKeyType = $this->getDefaultKeyType();
        $tableMapClassName = $this->getTableMapClassName();
        $script .= "
    /**
     * Sets a field from the object by name passed in as a string.
     *
     * @param string \$name
     * @param mixed \$value field value
     * @param string \$type The type of fieldname the \$name is of:
     *                one of the class type constants TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME
     *                TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_NUM.
     *                Defaults to TableMap::$defaultKeyType.
     *
     * @return \$this
     */
    public function setByName(string \$name, \$value, string \$type = TableMap::$defaultKeyType)
    {
        /** @var int \$pos */
        \$pos = {$tableMapClassName}::translateFieldName(\$name, \$type, TableMap::TYPE_NUM);
        \$this->setByPosition(\$pos, \$value);

        return \$this;
    }\n";
    }

    /**
     * @param string $script
     *
     * @return void
     */
    protected function addSetByPosition(string &$script): void
    {
        $table = $this->getTable();
        $script .= "
    /**
     * Set field by column position in xml schema.
     *
     * @param int \$pos Zero-based position in xml schema
     * @param mixed \$value field value
     *
     * @throws \RuntimeException Postion out of range
     *
     * @return \$this
     */
    public function setByPosition(int \$pos, \$value)
    {
        match (\$pos) {";
        foreach ($table->getColumns() as $i => $col) {
            $cfc = $col->getPhpName();

            $script .= "
            $i => \$this->set$cfc(\$value),";
        }
        $script .= "
            default => throw new RuntimeException(\"No column at position: \$pos\")
        };

        return \$this;
    }\n";
    }

    /**
     * @param string $script
     *
     * @return void
     */
    protected function addFromArray(string &$script): void
    {
        $this->declareGlobalFunction('array_key_exists');
        $defaultKeyType = $this->getDefaultKeyType();
        $table = $this->getTable();
        $script .= "
    /**
     * Populates the object using an array.
     *
     * This is particularly useful when populating an object from one of the
     * request arrays (e.g. \$_POST). This method goes through the column
     * names, checking to see whether a matching key exists in populated
     * array. If so the setByName() method is called for that column.
     *
     * You can specify the key type of the array by additionally passing one
     * of the class type constants TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME,
     * TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_NUM.
     * The default key type is the column's TableMap::$defaultKeyType.
     *
     * @param array<mixed> \$arr An array to populate the object from.
     * @param string \$keyType The type of keys the array uses.
     *
     * @return \$this
     */
    public function fromArray(array \$arr, string \$keyType = TableMap::$defaultKeyType)
    {
        \$keys = " . $this->getTableMapClassName() . "::getFieldNames(\$keyType);\n";

        foreach ($table->getColumns() as $num => $col) {
            $cfc = $col->getPhpName();
            $script .= "
        if (array_key_exists(\$keys[$num], \$arr)) {
            \$this->set$cfc(\$arr[\$keys[$num]]);
        }";
        } /* foreach */
        $script .= "

        return \$this;
    }\n";
    }

    /**
     * @param string $script
     *
     * @return void
     */
    protected function addImportFrom(string &$script): void
    {
        $defaultKeyType = $this->getDefaultKeyType();
        $script .= "
    /**
     * Populate the current object from a string, using a given parser format
     * <code>
     * \$book = new Book();
     * \$book->importFrom('JSON', '{\"Id\":9012,\"Title\":\"Don Juan\",\"ISBN\":\"0140422161\",\"Price\":12.99,\"PublisherId\":1234,\"AuthorId\":5678}');
     * </code>
     *
     * You can specify the key type of the array by additionally passing one
     * of the class type constants TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME,
     * TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_NUM.
     * The default key type is the column's TableMap::$defaultKeyType.
     *
     * @param mixed \$parser A AbstractParser instance, or a format name ('XML', 'YAML', 'JSON', 'CSV')
     * @param string \$data The source data to import from
     * @param string \$keyType The type of keys the array uses.
     *
     * @return \$this
     */
    public function importFrom(\$parser, string \$data, string \$keyType = TableMap::$defaultKeyType)
    {
        if (!\$parser instanceof AbstractParser) {
            \$parser = AbstractParser::getParser(\$parser);
        }

        \$this->fromArray(\$parser->toArray(\$data), \$keyType);

        return \$this;
    }\n";
    }

    /**
     * Adds a delete() method to remove the object form the datastore.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addDelete(string &$script): void
    {
        $this->addDeleteComment($script);
        $this->addDeleteOpen($script);
        $this->addDeleteBody($script);
        $this->addDeleteClose($script);
    }

    /**
     * Adds the comment for the delete function
     *
     * @see addDelete()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addDeleteComment(string &$script): void
    {
        $className = $this->getUnqualifiedClassName();
        $script .= "
    /**
     * Removes this object from datastore and sets delete attribute.
     *
     * @see $className::setDeleted()
     * @see $className::isDeleted()
     *
     * @param \Propel\Runtime\Connection\ConnectionInterface|null \$con
     *
     * @throws \Propel\Runtime\Exception\PropelException
     *
     * @return void
     */";
    }

    /**
     * Adds the function declaration for the delete function
     *
     * @see addDelete()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addDeleteOpen(string &$script): void
    {
        $script .= "
    public function delete(?ConnectionInterface \$con = null): void
    {";
    }

    /**
     * Adds the function body for the delete function
     *
     * @see addDelete()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addDeleteBody(string &$script): void
    {
        $tableMapClassName = $this->getTableMapClassName();

        $script .= "
        if (\$this->isDeleted()) {
            throw new PropelException('This object has already been deleted.');
        }

        \$con ??= Perpl::getServiceContainer()->getWriteConnection({$tableMapClassName}::DATABASE_NAME);

        \$con->transaction(function () use (\$con) {
            \$deleteQuery = " . $this->getQueryClassName() . "::create()
                ->filterByPrimaryKey(\$this->getPrimaryKey());";
        if ($this->getBuildProperty('generator.objectModel.addHooks')) {
            $script .= "
            \$ret = \$this->preDelete(\$con);";
            // apply behaviors
            $this->applyBehaviorModifier('preDelete', $script, '            ');
            $script .= "
            if (\$ret) {
                \$deleteQuery->delete(\$con);
                \$this->postDelete(\$con);";
            // apply behaviors
            $this->applyBehaviorModifier('postDelete', $script, '                ');
            $script .= "
                \$this->setDeleted(true);
            }";
        } else {
            // apply behaviors
            $this->applyBehaviorModifier('preDelete', $script, '            ');
            $script .= "
            \$deleteQuery->delete(\$con);";
            // apply behaviors
            $this->applyBehaviorModifier('postDelete', $script, '            ');
            $script .= "
            \$this->setDeleted(true);";
        }

        $script .= "
        });";
    }

    /**
     * Adds the function close for the delete function
     *
     * @see addDelete()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addDeleteClose(string &$script): void
    {
        $script .= "
    }\n";
    }

    /**
     * Adds a reload() method to re-fetch the data for this object from the database.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addReload(string &$script): void
    {
        $tableMapClass = $this->getTableMapClass();
        $queryClassName = $this->getQueryClassName();
        $script .= "
    /**
     * Reloads this object from datastore based on primary key and (optionally) resets all associated objects.
     *
     * This will only work if the object has been saved and has a valid primary key set.
     *
     * @param bool \$deep (optional) Whether to also de-associated any related objects.
     * @param \Propel\Runtime\Connection\ConnectionInterface|null \$con (optional) The ConnectionInterface connection to use.
     *
     * @throws \Propel\Runtime\Exception\PropelException - if this object is deleted, unsaved or doesn't have pk match in db
     *
     * @return void
     */
    public function reload(bool \$deep = false, ?ConnectionInterface \$con = null): void
    {
        if (\$this->isDeleted()) {
            throw new PropelException('Cannot reload a deleted object.');
        }

        if (\$this->isNew()) {
            throw new PropelException('Cannot reload an unsaved object.');
        }

        \$con ??= Perpl::getServiceContainer()->getReadConnection({$tableMapClass}::DATABASE_NAME);

        \$dataFetcher = {$queryClassName}::create(null, \$this->buildPkeyCriteria())->fetch(\$con);
        \$row = \$dataFetcher->fetch();
        \$dataFetcher->close();
        if (!\$row || \$row === true) {
            throw new PropelException('Cannot find matching row in the database to reload object values.');
        }
        \$this->hydrate(\$row, 0, true, \$dataFetcher->getIndexType());\n";

        /** @var array<\Propel\Generator\Builder\Om\ObjectBuilder\ColumnTypes\LazyLoadColumnCodeProducer> $lazyLoadCodeProducers */
        $lazyLoadCodeProducers = array_filter($this->columnCodeProducers, fn (ColumnCodeProducer $p) => $p instanceof LazyLoadColumnCodeProducer);
        foreach ($lazyLoadCodeProducers as $producer) {
            $script .= $producer->getReloadStatement();
        }

        $script .= "
        if (\$deep) {";

        foreach ($this->fkRelationCodeProducers as $producer) {
            $producer->addOnReloadCode($script);
        }

        foreach ($this->incomingRelationCodeProducers as $producer) {
            $producer->addOnReloadCode($script);
        }

        foreach ($this->crossRelationCodeProducers as $producer) {
            $producer->addOnReloadCode($script);
        }

        $script .= "
        }
    }\n";
    }

    /**
     * Adds the methods related to refreshing, saving and deleting the object.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addManipulationMethods(string &$script): void
    {
        $this->addReload($script);
        $this->addDelete($script);
        $this->addSave($script);
        $this->addDoSave($script);
        $script .= $this->addDoInsert();
        $script .= $this->addDoUpdate();
    }

    /**
     * @param string $script
     *
     * @return void
     */
    protected function addHashCode(string &$script): void
    {
        $this->declareClass('\RuntimeException');
        $this->declareGlobalFunction('spl_object_id', 'sprintf');

        $primaryKeyFKNames = [];
        foreach ($this->getTable()->getForeignKeys() as $foreignKey) {
            if ($foreignKey->getLocalPrimaryKeys()) {
                $primaryKeyFKNames[] = 'a' . $this->getFKPhpNameAffix($foreignKey);
            }
        }

        $script .= "
    /**
     * Same as {@see static::hashCodePk()}, except it builds an object hash
     * when PK is not available.
     *
     * @return string|int
     */
    public function hashCode(): string|int
    {
        return \$this->hashCodePk() ?? sprintf('%016x%016x', spl_object_id(\$this), 0);
    }

    /**
     * Return a hash-like value of the primary key.
     *
     * @return string|int|null
     */
    public function hashCodePk(): string|int|null
    {";
        // use PK if available
        $pkColumnCodeProducers = array_filter($this->columnCodeProducers, fn (ColumnCodeProducer $p) => $p->getColumn()->isPrimaryKey());
        if ($pkColumnCodeProducers) {
            $accessors = array_map(fn (ColumnCodeProducer $p) => $p->getAccessValueStatement(false), $pkColumnCodeProducers);

            // ints and short strings can be used directly
            $isShortPrintable = count($pkColumnCodeProducers) === 1 && array_all($pkColumnCodeProducers, fn (ColumnCodeProducer $p) => match ($p->getColumn()->getPhpType()) {
                    'int' => true,
                    'string' => match ($p->getColumn()->getColumnType()) {
                        ColumnType::CHAR,
                        ColumnType::VARCHAR => $p->getColumn()->getTypeMapping()->getSize() <= 64,
                        ColumnType::DATE,
                        ColumnType::DATETIME,
                        ColumnType::DECIMAL,
                        ColumnType::ENUM_NATIVE,
                        ColumnType::TIME,
                        ColumnType::TIMESTAMP,
                        ColumnType::UUID,
                        ColumnType::UUID_BINARY,
                            => true,
                        default => false
                    },
                    default => false
            });

            if ($isShortPrintable) {
                $valueField = reset($accessors);

                $script .= "
        if ($valueField !== null) {
            return $valueField;
        }\n";
            } else {
                $this->declareGlobalFunction('json_encode', 'hash', 'strlen');
                $this->declareGlobalConstant('JSON_UNESCAPED_UNICODE', 'JSON_THROW_ON_ERROR');

                $checks = array_map(fn (string $accessor) => "$accessor !== null", $accessors);
                $offset = '                     ';
                $checkExpression = implode(" &&\n$offset", $checks);

                $script .= "
        \$pkIsValid = $checkExpression;
        
        if (\$pkIsValid) {
            \$data = json_encode(\$this->getPrimaryKey(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            return strlen(\$data) <= 64 ? \$data : hash('md4', \$data);
        }\n";
            }
        }

        // use foreign object hashes if available
        if ($primaryKeyFKNames) {
            $this->declareGlobalFunction('json_encode', 'hash', 'strlen');
            $this->declareGlobalConstant('JSON_UNESCAPED_UNICODE', 'JSON_THROW_ON_ERROR');

            $fkNamesString = "['" . implode("', '", $primaryKeyFKNames) . "']";
            $script .= "
        \$fkFieldNames = $fkNamesString;
        \$foreignPksAreValid = true;
        \$primaryKeyFKs = [];
        foreach (\$fkFieldNames as \$fkFieldName) {
            \$fkObject = \$this->\$fkFieldName;
            if (!\$fkObject) {
                \$foreignPksAreValid = false;

                break;
            }
            \$primaryKeyFKs[] = 'oid_' . spl_object_id(\$fkObject);
        }

        if (\$foreignPksAreValid) {
            \$data = json_encode(\$primaryKeyFKs, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            return strlen(\$data) <= 64 ? \$data : hash('md4', \$data);
        }\n";
        }
        $script .= "
        return null;
    }\n";
    }

    /**
     * Adds the correct getPrimaryKey() method for this object.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addGetPrimaryKey(string &$script): void
    {
        $pkColumnCodeProducers = array_filter($this->columnCodeProducers, fn (ColumnCodeProducer $p) => $p->getColumn()->isPrimaryKey());
        if (!$pkColumnCodeProducers) {
            $this->addGetPrimaryKeyNoPK($script);

            return;
        }

        $accessors = array_map(fn (ColumnCodeProducer $p) => $p->getAccessValueStatement(false), $pkColumnCodeProducers);
        $docType = $this->getTable()->getPrimaryKeyDocType(true);

        if (count($accessors) === 1) {
            $accessor = reset($accessors);
            $script .= "
    /**
     * Returns the primary key for this object (row).
     *
     * @return $docType
     */
    public function getPrimaryKey(): $docType
    {
        return {$accessor};
    }\n";
        } else {
            $accessorsBlock = implode(",\n            ", $accessors);
            $script .= "
    /**
     * Returns the composite primary key for this object.
     * The array elements will be in same order as specified in XML.
     *
     * @return $docType
     */
    public function getPrimaryKey(): array
    {
        return [
            $accessorsBlock,
        ];
    }\n";
        }
    }

    /**
     * Adds the getPrimaryKey() method for objects that have no primary key.
     * This "feature" is deprecated, since the getPrimaryKey() method is not required
     * by the Persistent interface (or used by the templates). Hence, this method is also
     * deprecated.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addGetPrimaryKeyNoPK(string &$script): void
    {
        $script .= "
    /**
     * Returns NULL since this table doesn't have a primary key.
     * This method exists only for BC and is deprecated!
     *
     * @return null
     */
    public function getPrimaryKey()
    {
        return null;
    }\n";
    }

    /**
     * Adds the correct setPrimaryKey() method for this object.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addSetPrimaryKey(string &$script): void
    {
        $pkeys = $this->getTable()->getPrimaryKey();
        if (count($pkeys) == 1) {
            $this->addSetPrimaryKeySinglePK($script);
        } elseif (count($pkeys) > 1) {
            $this->addSetPrimaryKeyMultiPK($script);
        }
    }

    /**
     * Adds the setPrimaryKey() method for tables that contain a single-column primary key.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addSetPrimaryKeySinglePK(string &$script): void
    {
        $pkeys = $this->getTable()->getPrimaryKey();
        $col = $pkeys[0];
        // HACK: monkey-patch ENUM_/SET_BINARY type
        $ctype = match ($col->getColumnType()) {
            ColumnType::ENUM_BINARY => 'string',
            ColumnType::SET_BINARY => 'array',
            default => $col->getPhpType(),
        };
        $clo = $col->getLowercasedName();
        $phpName = $col->getPhpName();

        $script .= "
    /**
     * Generic method to set the primary key ([$clo] column).
     *
     * @param $ctype|null \$key Primary key.
     *
     * @return \$this
     */
    public function setPrimaryKey(?$ctype \$key = null)
    {
        return \$this->set{$phpName}(\$key);
    }\n";
    }

    /**
     * Adds the setPrimaryKey() method for tables that contain a multi-column primary key.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addSetPrimaryKeyMultiPK(string &$script): void
    {
        $docType = $this->getTable()->getPrimaryKeyDocType(false);
        $script .= "
    /**
     * Set the [composite] primary key.
     *
     * @param $docType \$keys The elements of the composite key (order must match the order in XML file).
     *
     * @return \$this
     */
    public function setPrimaryKey(array \$keys)
    {
        return \$this";
        foreach ($this->getTable()->getPrimaryKey() as $i => $pk) {
            $phpName = $pk->getPhpName();
            $script .= "
            ->set{$phpName}(\$keys[$i])";
        }
        $script .= ";
    }\n";
    }

    /**
     * Adds the isPrimaryKeyNull() method
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addIsPrimaryKeyNull(string &$script): void
    {
        $table = $this->getTable();
        $pkeys = $table->getPrimaryKey();
        $checks = array_map(fn ($col) => "\$this->get{$col->getPhpName()}() === null", $pkeys);

        if (count($pkeys) === 1) {
            $returnExpression = $checks[0];
        } elseif ($pkeys) {
            $returnExpression = '(' . implode(') && (', $checks) . ')';
        } else {
            $returnExpression = 'false';
        }

        $script .= "
    /**
     * Returns true if the primary key for this object is null.
     *
     * @return bool
     */
    public function isPrimaryKeyNull(): bool
    {
        return {$returnExpression};
    }\n";
    }

    /**
     * Constructs variable name for fkey-related objects.
     *
     * @param \Propel\Generator\Model\ForeignKey $fk
     *
     * @return string
     */
    public function getFKVarName(ForeignKey $fk): string
    {
        return 'a' . $fk->getIdentifier();
    }

    /**
     * Constructs variable name for objects which referencing current table by specified foreign key.
     *
     * @param \Propel\Generator\Model\ForeignKey $fk
     *
     * @return string
     */
    public function getRefFKCollVarName(ForeignKey $fk): string
    {
        return 'coll' . $fk->getIdentifierReversed($this->getPluralizer());
    }

    /**
     * Constructs variable name for single object which references current table by specified foreign key
     * which is ALSO a primary key (hence one-to-one relationship).
     *
     * @param \Propel\Generator\Model\ForeignKey $fk
     *
     * @return string
     */
    public function getPKRefFKVarName(ForeignKey $fk): string
    {
        return 'single' . $fk->getIdentifierReversed();
    }

    /**
     * Returns a PHP boolean expression checking whether any scheduled-deletion
     * collection for the given incoming foreign key is non-empty.
     *
     * @param \Propel\Generator\Model\ForeignKey $foreignKey
     *
     * @return string
     */
    public function getScheduledDeletionCondition(ForeignKey $foreignKey): string
    {
        $varNames = [];
        if (!$foreignKey->isLocalPrimaryKey()) {
            $relationName = $this->getRefFKPhpNameAffix($foreignKey, true);
            $varNames[] = lcfirst($relationName) . 'ScheduledForDeletion';
        }

        foreach ($this->crossRelationCodeProducers as $codeProducer) {
            if ($codeProducer->getCrossRelation()->getIncomingForeignKey() !== $foreignKey) {
                continue;
            }
            $varNames[] = $codeProducer->getAttributeScheduledForDeletionName();
        }

        if (!$varNames) {
            return 'false';
        }

        $conditions = array_map(fn (string $property) => "(\$this->{$property} !== null && !\$this->{$property}->isEmpty())", $varNames);

        return implode(' || ', $conditions);
    }

    /**
     * Adds the workhourse doSave() method.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addDoSave(string &$script): void
    {
        $table = $this->getTable();

        $reloadOnUpdate = $table->isReloadOnUpdate();
        $reloadOnInsert = $table->isReloadOnInsert();

        $script .= "
    /**
     * Performs the work of inserting or updating the row in the database.
     *
     * If the object is new, it inserts it; otherwise an update is performed.
     * All related objects are also updated in this method.
     *
     * @see static::save()
     *
     * @param \Propel\Runtime\Connection\ConnectionInterface \$con";
        if ($reloadOnUpdate || $reloadOnInsert) {
            $script .= "
     * @param bool \$skipReload Whether to skip the reload for this object from database.";
        }
        $script .= "
     *
     * @return int The number of rows affected by this insert/update and any referring fk objects' save() operations.
     */
    protected function doSave(ConnectionInterface \$con" . ($reloadOnUpdate || $reloadOnInsert ? ', $skipReload = false' : '') . "): int
    {
        if (\$this->alreadyInSave) {
            return 0;
        }

        \$affectedRows = 0; // initialize var to track total num of affected rows
        \$this->alreadyInSave = true;\n";
        if ($reloadOnInsert || $reloadOnUpdate) {
            $script .= "
        \$reloadObject = false;\n";
        }

        if (count($table->getForeignKeys())) {
            $script .= "
        // We call the save method on the following object(s) if they
        // were passed to this object by their corresponding set
        // method. This object relates to these object(s) by a
        // foreign key reference.\n";

            foreach ($this->fkRelationCodeProducers as $producer) {
                $producer->addDeleteScheduledItemsCode($script);
            }
        }

        $hasPostDoSave = $this->hasBehaviorModifier('postDoSave');
        if ($hasPostDoSave) {
            if ($this->hasBehaviorModifier('preUpdate')) {
                $script .= "
        \$isInsert = \$this->isNew();";
            }
            $script .= "
        \$wasPersisted = false;";
        }
        $this->applyBehaviorModifier('preDoSave', $script, '        ');

        $script .= "
        if (\$this->isNew() || \$this->isModified()) {
            // persist changes
            if (\$this->isNew()) {
                \$this->doInsert(\$con);
                \$affectedRows += 1;";
        if ($reloadOnInsert) {
            $script .= "
                if (!\$skipReload) {
                    \$reloadObject = true;
                }";
        }
        $script .= "
            } else {
                \$affectedRows += \$this->doUpdate(\$con);";
        if ($reloadOnUpdate) {
            $script .= "
                if (!\$skipReload) {
                    \$reloadObject = true;
                }";
        }
        $script .= "
            }";

        // We need to rewind any LOB columns
        foreach ($table->getColumns() as $col) {
            $clo = $col->getLowercasedName();
            if ($col->isLobType()) {
                $this->declareGlobalFunction('is_resource', 'rewind');
                $script .= "
            // Rewind the $clo LOB column, since PDO does not rewind after inserting value.
            if (\$this->$clo !== null && is_resource(\$this->$clo)) {
                rewind(\$this->$clo);
            }\n";
            }
        }

        $script .= "
            \$this->resetModified();";

        if ($hasPostDoSave) {
            $script .= "
            \$wasPersisted = true;";
        }
        $script .= "
        }\n";

        foreach ($this->crossRelationCodeProducers as $producer) {
            $producer->addDeleteScheduledItemsCode($script);
        }

        foreach ($this->incomingRelationCodeProducers as $producer) {
            $producer->addDeleteScheduledItemsCode($script);
        }

        if ($hasPostDoSave) {
            $this->addDoSavePostReferrers($script, $reloadOnUpdate);
        }

        $script .= "
        \$this->alreadyInSave = false;\n";
        if ($reloadOnInsert || $reloadOnUpdate) {
            $script .= "
        if (\$reloadObject) {
            \$this->reload((bool)\$con);
        }\n";
        }
        $script .= "
        return \$affectedRows;
    }\n";
    }

    /**
     * Emits post-referrer doSave() behavior hooks (e.g. deferred aggregate recomputation)
     * and persists any resulting column changes in a single update.
     *
     * @param string $script The script will be modified in this method.
     * @param bool $reloadOnUpdate
     *
     * @return void
     */
    protected function addDoSavePostReferrers(string &$script, bool $reloadOnUpdate): void
    {
        $this->applyBehaviorModifier('postDoSave', $script, '        ');
        if ($this->hasBehaviorModifier('preUpdate')) {
            // Only apply preUpdate behavior modifiers (e.g. timestampable) when an
            // existing row was unmodified before doSave() and became dirty afterward.
            $script .= "
        if (!\$isInsert && !\$wasPersisted && \$this->isModified()) {";
            $this->applyBehaviorModifier('preUpdate', $script, '            ');
            $script .= "
        }";
        }
        $script .= "
        if (\$this->isModified()) {
            \$updatedRows = \$this->doUpdate(\$con);
            if (!\$wasPersisted) {
                \$affectedRows += \$updatedRows;
            }";
        if ($reloadOnUpdate) {
            $script .= "
            if (!\$skipReload) {
                \$reloadObject = true;
            }";
        }
        $script .= "
            \$this->resetModified();
        }\n";
    }

    /**
     * get the doInsert() method code
     *
     * @return string the doInsert() method code
     */
    protected function addDoInsert(): string
    {
        $table = $this->getTable();
        $isMssql = $this->getPlatform() instanceof MssqlPlatform;

        $script = "
    /**
     * Insert the row in the database.
     *
     * @see static::doSave()
     *
     * @param \Propel\Runtime\Connection\ConnectionInterface \$con";
        if ($isMssql && $this->getTable()->getIdMethod() != IdMethod::NO_ID_METHOD) {
            $script .= "
     *
     * @throws \Propel\Runtime\Exception\PropelException";
        }
        if (!$isMssql) {
            $script .= "
     *
     * @throws \RuntimeException
     * @throws \Propel\Runtime\Exception\PropelException";
        }

        $script .= "
     *
     * @return void
     */
    protected function doInsert(ConnectionInterface \$con): void
    {";
        if (!$this->getPlatform() instanceof MssqlPlatform) {
            $script .= $this->addDoInsertBodyRaw();
        } else {
            if ($table->hasAutoIncrementPrimaryKey()) {
                $incrementedColumnName = $this->getColumnConstant($table->getAutoIncrementPrimaryKey());
                $script .= "
        \$this->modifiedColumns[$incrementedColumnName] = true;";
            }
            $script .= "
        \$criteria = \$this->buildCriteria();";
            $script .= $this->getTable()->getIdMethod() !== IdMethod::NO_ID_METHOD
                ? $this->addDoInsertBodyWithIdMethod()
                : $this->addDoInsertBodyStandard();
        }
        $script .= "
        \$this->setNew(false);
    }\n";

        return $script;
    }

    /**
     * @return string
     */
    protected function addDoInsertBodyStandard(): string
    {
        return "
        \$pk = \$criteria->doInsert(\$con);";
    }

    /**
     * @return string
     */
    protected function addDoInsertBodyWithIdMethod(): string
    {
        $table = $this->getTable();
        $script = '';
        foreach ($table->getPrimaryKey() as $col) {
            if (!$col->isAutoIncrement()) {
                continue;
            }
            $colConst = $this->getColumnConstant($col);
            if (!$table->isAllowPkInsert()) {
                $script .= "
        if (\$criteria->keyContainsValue($colConst) ) {
            throw new PropelException('Cannot insert a value for auto-increment primary key (' . $colConst . ')');
        }";
                if (!$this->getPlatform()->supportsInsertNullPk()) {
                    $script .= "
        // remove pkey col since this table uses auto-increment and passing a null value for it is not valid
        \$criteria->remove($colConst);";
                }
            } elseif (!$this->getPlatform()->supportsInsertNullPk()) {
                $script .= "
        // remove pkey col if it is null since this table does not accept that
        if (\$criteria->hasUpdateValue($colConst) && !\$criteria->keyContainsValue($colConst) ) {
            \$criteria->remove($colConst);
        }";
            }
        }

        $script .= $this->addDoInsertBodyStandard();

        foreach ($table->getPrimaryKey() as $col) {
            if (!$col->isAutoIncrement()) {
                continue;
            }
            if ($table->isAllowPkInsert()) {
                $script .= "
        if (\$pk !== null) {
            \$this->set" . $col->getPhpName() . "(\$pk);  //[IMV] update autoincrement primary key
        }";
            } else {
                $script .= "
        \$this->set" . $col->getPhpName() . '($pk);  //[IMV] update autoincrement primary key';
            }
        }

        return $script;
    }

    /**
     * Boosts ActiveRecord::doInsert() by doing more calculations at buildtime.
     *
     * @throws \Propel\Runtime\Exception\PropelException
     *
     * @return string
     */
    protected function addDoInsertBodyRaw(): string
    {
        $this->declareClasses(
            PDO::class,
            Perpl::class,
        );
        $this->declareGlobalFunction('implode', 'array_keys');

        $table = $this->getTable();
        /** @var \Propel\Generator\Platform\DefaultPlatform $platform */
        $platform = $this->getPlatform();
        $pkSequenceName = $table->resolveDefaultIdSequenceName() ?? '';
        $tableName = $this->quoteIdentifier($table->getName());
        $uneditableColumns = [];

        $script = '';

        foreach ($table->getPrimaryKey() as $column) {
            if (!$column->isAutoIncrement()) {
                continue;
            }
            $constantName = $this->getColumnConstant($column);
            $fieldVariable = '$this->' . $column->getLowercasedName();

            if (!$table->isAllowPkInsert()) {
                $script .= "
        if ($fieldVariable !== null) {
            throw new PropelException('Cannot insert a value for auto-increment primary key ($constantName)');
        }\n";
            }

            if ($platform->supportsInsertNullPk() && !$table->getIdMethod()->isGetIdBeforeInsert()) {
                $script .= "
        \$this->modifiedColumns[$constantName] = true;";
            }

            if (!$table->isAllowPkInsert() && !$platform->supportsInsertNullPk() && !$table->getIdMethod()->isGetIdBeforeInsert()) {
                $uneditableColumns[] = $column;
            }
        }

        // if non auto-increment but using sequence, get the id first
        if ($table->getIdMethod()->isGetIdBeforeInsert()) {
            $column = $table->getFirstPrimaryKeyColumn();
            if (!$column) {
                throw new PropelException('Cannot find primary key column in table `' . $table->getName() . '`.');
            }
            $constantName = $this->getColumnConstant($column);
            $fieldVariable = $column->getLowercasedName();
            $loadNextSequenceValueStatement = $platform->buildLoadNextSequenceValueStatement(
                "\$this->{$fieldVariable}",
                '$con',
                $pkSequenceName,
                '                ',
                $column->getPhpType(),
            );
            $script .= "
        if (\$this->{$fieldVariable} === null) {
            try {{$loadNextSequenceValueStatement}
            } catch (Exception \$e) {
                throw new PropelException('Unable to get sequence id.', 0, \$e);
            }
            \$this->modifiedColumns[$constantName] = true;
        }\n";
        }

        $script .= "
        \$modifiedColumns = [];
        \$index = 0;";

        foreach ($table->getColumns() as $column) {
            if (in_array($column, $uneditableColumns)) {
                continue;
            }
            $constantName = $this->getColumnConstant($column);
            $identifier = var_export($this->quoteIdentifier($column->getName()), true);
            $script .= "
        if (\$this->isColumnModified($constantName)) {
            \$modifiedColumns[':p' . \$index++] = $identifier;
        }";
        }

        $escapedTableName = addcslashes($tableName, '"');
        $script .= "
        \$columnList = implode(', ', \$modifiedColumns);
        \$columnValues = implode(', ', array_keys(\$modifiedColumns));
        \$sql = \"INSERT INTO $escapedTableName (\$columnList) VALUES (\$columnValues)\";

        try {
            \$stmt = \$con->prepare(\$sql);
            if (!\$stmt) {
                throw new RuntimeException(\"Failed to build PreparedStatement for SQL '\$sql'\");
            }
            foreach (\$modifiedColumns as \$identifier => \$columnName) {
                switch (\$columnName) {";

        $tab = '                        ';
        foreach ($this->columnCodeProducers as $columnCodeProducer) {
            $column = $columnCodeProducer->getColumn();
            if (in_array($column, $uneditableColumns)) {
                continue;
            }
            $columnNameCase = var_export($this->quoteIdentifier($column->getName()), true);
            $accessValueStatement = $columnCodeProducer->getAccessValueStatement();
            $bindValueStatement = $platform->getColumnBindingPHP($column, '$identifier', $accessValueStatement, $tab);
            $script .= "
                    case $columnNameCase:$bindValueStatement

                        break;";
        }
        $script .= "
                }
            }
            \$stmt->execute();
        } catch (Exception \$e) {
            Perpl::log(\$e->getMessage(), Perpl::LOG_ERR);

            throw new PropelException(\"Unable to execute INSERT statement [\$sql]\", 0, \$e);
        }\n";

        // if auto-increment, get the id after
        if ($table->getIdMethod()->isGetIdAfterInsert()) {
            $lastInsertedIdStatement = $platform->buildLastInsertedIdStatement(
                '$pk',
                '$con',
                $pkSequenceName,
            );
            $script .= "
        try {{$lastInsertedIdStatement}
        } catch (Exception \$e) {
            throw new PropelException('Unable to get autoincrement id.', 0, \$e);
        }";
            $column = $table->getFirstPrimaryKeyColumn();
            if ($column) {
                $columnName = $column->getPhpName();
                $cast = $column->isNumericType() ? '(int)' : '(string)';
                $setValueStatement = "\$this->set{$columnName}($cast\$pk);";

                $script .= !$table->isAllowPkInsert()
                    ? "\n        $setValueStatement"
                    : "
        if (\$pk !== null) {
            $setValueStatement
        }";
            }
            $script .= "\n";
        }

        return $script;
    }

    /**
     * get the doUpdate() method code
     *
     * @return string the doUpdate() method code
     */
    protected function addDoUpdate(): string
    {
        return "
    /**
     * Update the row in the database.
     *
     * @see static::doSave()
     *
     * @param \Propel\Runtime\Connection\ConnectionInterface \$con
     *
     * @return int Number of updated rows
     */
    protected function doUpdate(ConnectionInterface \$con): int
    {
        \$selectCriteria = \$this->buildPkeyCriteria();
        \$valuesCriteria = \$this->buildCriteria();

        return \$selectCriteria->doUpdate(\$valuesCriteria, \$con);
    }\n";
    }

    /**
     * Adds the $alreadyInSave attribute, which prevents attempting to re-save the same object.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addAlreadyInSaveAttribute(string &$script): void
    {
        $script .= "
    /**
     * Flag to prevent endless save loop, if this object is referenced
     * by another object which falls in this transaction.
     */
    protected bool \$alreadyInSave = false;\n";
    }

    /**
     * Adds the save() method.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addSave(string &$script): void
    {
        $this->addSaveComment($script);
        $this->addSaveOpen($script);
        $this->addSaveBody($script);
        $this->addSaveClose($script);
    }

    /**
     * Adds the comment for the save method
     *
     * @see addSave()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addSaveComment(string &$script): void
    {
        $table = $this->getTable();
        $reloadOnUpdate = $table->isReloadOnUpdate();
        $reloadOnInsert = $table->isReloadOnInsert();

        $script .= "
    /**
     * Persists this object to the database.
     *
     * If the object is new, it inserts it; otherwise an update is performed.
     * All modified related objects will also be persisted in the doSave()
     * method. This method wraps all precipitate database operations in a
     * single transaction.";
        if ($reloadOnUpdate) {
            $script .= "
     *
     * Since this table was configured to reload rows on update, the object will
     * be reloaded from the database if an UPDATE operation is performed (unless
     * the \$skipReload parameter is TRUE).";
        }
        if ($reloadOnInsert) {
            $script .= "
     *
     * Since this table was configured to reload rows on insert, the object will
     * be reloaded from the database if an INSERT operation is performed (unless
     * the \$skipReload parameter is TRUE).";
        }
        $script .= "
     *
     * @param \Propel\Runtime\Connection\ConnectionInterface|null \$con";
        if ($reloadOnUpdate || $reloadOnInsert) {
            $script .= "
     * @param bool \$skipReload Whether to skip the reload for this object from database.";
        }
        $script .= "
     *
     * @throws \Propel\Runtime\Exception\PropelException
     *
     * @return int The number of rows affected by this insert/update and any referring fk objects' save() operations.
     */";
    }

    /**
     * Adds the function declaration for the save method
     *
     * @see addSave()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addSaveOpen(string &$script): void
    {
        $table = $this->getTable();
        $reloadOnUpdate = $table->isReloadOnUpdate();
        $reloadOnInsert = $table->isReloadOnInsert();
        $script .= "
    public function save(?ConnectionInterface \$con = null" . ($reloadOnUpdate || $reloadOnInsert ? ', bool $skipReload = false' : '') . "): int
    {";
    }

    /**
     * Adds the function body for the save method
     *
     * @see addSave()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addSaveBody(string &$script): void
    {
        $table = $this->getTable();
        $reloadOnUpdate = $table->isReloadOnUpdate();
        $reloadOnInsert = $table->isReloadOnInsert();
        $tableMapClassName = $this->getTableMapClassName();
        $this->referencedClasses->registerFunction('assert');
        $ownStubClassName = $this->getObjectClassName();

        $script .= "
        if (\$this->isDeleted()) {
            throw new PropelException('You cannot save an object that has been deleted.');
        }

        if (\$this->alreadyInSave) {
            return 0;
        }

        \$con ??= Perpl::getServiceContainer()->getWriteConnection({$tableMapClassName}::DATABASE_NAME);

        return \$con->transaction(function () use (\$con" . ($reloadOnUpdate || $reloadOnInsert ? ', $skipReload' : '') . ') {';

        if ($this->getBuildProperty('generator.objectModel.addHooks')) {
            // save with runtime hooks
            $script .= "
            \$ret = \$this->preSave(\$con);
            \$isInsert = \$this->isNew();";
            $this->applyBehaviorModifier('preSave', $script, '            ');
            $script .= "
            if (\$isInsert) {
                \$ret = \$ret && \$this->preInsert(\$con);";
            $this->applyBehaviorModifier('preInsert', $script, '                ');
            $script .= "
            } else {
                \$ret = \$ret && \$this->preUpdate(\$con);";
            $this->applyBehaviorModifier('preUpdate', $script, '                ');
            $script .= "
            }
            if (\$ret) {
                \$affectedRows = \$this->doSave(\$con" . ($reloadOnUpdate || $reloadOnInsert ? ', $skipReload' : '') . ");
                if (\$isInsert) {
                    \$this->postInsert(\$con);";
            $this->applyBehaviorModifier('postInsert', $script, '                    ');
            $script .= "
                } else {
                    \$this->postUpdate(\$con);";
            $this->applyBehaviorModifier('postUpdate', $script, '                    ');
            $script .= "
                }
                \$this->postSave(\$con);";
            $this->applyBehaviorModifier('postSave', $script, '                ');
            $script .= "
                if (\$isInsert) {
                    assert(\$this instanceof $ownStubClassName);
                    $tableMapClassName::addInstanceToPool(\$this);
                }
            } else {
                \$affectedRows = 0;
            }

            return \$affectedRows;";
        } else {
            // save without runtime hooks
            $script .= "
            \$isInsert = \$this->isNew();";
            $this->applyBehaviorModifier('preSave', $script, '            ');
            if ($this->hasBehaviorModifier('preUpdate')) {
                $script .= "
            if (!\$isInsert) {";
                $this->applyBehaviorModifier('preUpdate', $script, '                ');
                $script .= "
            }";
            }
            if ($this->hasBehaviorModifier('preInsert')) {
                $script .= "
            if (\$isInsert) {";
                $this->applyBehaviorModifier('preInsert', $script, '                ');
                $script .= "
            }";
            }
            $script .= "
            \$affectedRows = \$this->doSave(\$con" . ($reloadOnUpdate || $reloadOnInsert ? ', $skipReload' : '') . ');';
            $this->applyBehaviorModifier('postSave', $script, '            ');
            if ($this->hasBehaviorModifier('postUpdate')) {
                $script .= "
            if (!\$isInsert) {";
                $this->applyBehaviorModifier('postUpdate', $script, '                ');
                $script .= "
            }";
            }
            if ($this->hasBehaviorModifier('postInsert')) {
                $script .= "
            if (\$isInsert) {";
                $this->applyBehaviorModifier('postInsert', $script, '                ');
                $script .= "
            }";
            }
            $script .= "
            assert(\$this instanceof $ownStubClassName);
            $tableMapClassName::addInstanceToPool(\$this);

            return \$affectedRows;";
        }

        $script .= "
        });";
    }

    /**
     * Adds the function close for the save method
     *
     * @see addSave()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addSaveClose(string &$script): void
    {
        $script .= "
    }\n";
    }

    /**
     * Adds the ensureConsistency() method to ensure that internal state is correct.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addEnsureConsistency(string &$script): void
    {
        $table = $this->getTable();

        /**
         * @var array<array{foreignObjectVar:string, columnVarName:string, getterId:string}> $fkProperties
         */
        $fkProperties = [];
        foreach ($table->getColumns() as $col) {
            if (!$col->isForeignKey()) {
                continue;
            }
            $clo = $col->getLowercasedName();
            foreach ($col->getForeignKeys() as $fk) {
                $foreignTable = $table->getDatabase()->getTable($fk->getForeignTableName());
                $colFK = $foreignTable->getColumn($fk->getMappedForeignColumn($col->getName()));
                if (!$colFK) {
                    continue;
                }
                $fkProperties[] = [
                    'foreignObjectVar' => $this->getFKVarName($fk),
                    'columnVarName' => $clo,
                    'getterId' => $colFK->getPhpName(),
                ];
            }
        }

        $script .= $this->renderLocalTemplate('ensureConsistencyTemplate', [
            'fkProperties' => $fkProperties,
        ]);
    }

    /**
     * Adds the copy() method, which (in complex OM) includes the $deepCopy param for making copies of related objects.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addCopy(string &$script): void
    {
        $this->addCopyInto($script);

        $script .= $this->renderLocalTemplate('copyTemplate', [
            'objectInstanceCreationCode' => '$copyObj = new $clazz();',
        ]);
    }

    /**
     * Adds the copyInto() method, which takes an object and sets contents to match current object.
     * In complex OM this method includes the $deepCopy param for making copies of related objects.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addCopyInto(string &$script): void
    {
        $table = $this->getTable();
        $ownModelClassName = $this->getTable()->getQualifiedClassName();

        $script .= "
    /**
     * Sets contents of passed object to values from current object.
     *
     * If desired, this method can also make copies of all associated (fkey referrers)
     * objects.
     *
     * @param object \$copyObj An object of $ownModelClassName (or compatible) type.
     * @param bool \$deepCopy Whether to also copy all rows that refer (by fkey) to the current row.
     * @param bool \$makeNew Whether to reset autoincrement PKs and make the object new.
     *
     * @return void
     */
    public function copyInto(object \$copyObj, bool \$deepCopy = false, bool \$makeNew = true): void
    {";

        $autoIncCols = [];
        foreach ($table->getColumns() as $col) {
            /** @var \Propel\Generator\Model\Column $col */
            if ($col->isAutoIncrement()) {
                $autoIncCols[] = $col;
            }
        }

        foreach ($table->getColumns() as $col) {
            if (!in_array($col, $autoIncCols, true)) {
                $script .= "
        \$copyObj->set" . $col->getPhpName() . '($this->get' . $col->getPhpName() . '());';
            }
        }

        // Avoid useless code by checking to see if there are any referrers
        // to this table:
        if (count($table->getReferrers()) > 0) {
            $script .= "

        if (\$deepCopy) {
            // important: temporarily setNew(false) because this affects the behavior of
            // the getter/setter methods for fkey referrer objects.
            \$copyObj->setNew(false);\n";
            foreach ($table->getReferrers() as $fk) {
                //HL: commenting out self-referential check below
                //        it seems to work as expected and is probably desirable to have those referrers from same table deep-copied.
                //if ( $fk->getTable()->getName() != $table->getName() ) {

                if ($fk->isLocalPrimaryKey()) {
                    $afx = $fk->getIdentifierReversed();
                    $script .= "
            \$relObj = \$this->get$afx();
            if (\$relObj) {
                \$copyObj->set$afx(\$relObj->copy(\$deepCopy));
            }";
                } elseif ($fk->getForeignTable() === $fk->getTable()) {
                    $script .= "
            foreach (\$this->get" . $this->getRefFKPhpNameAffix($fk, true) . "() as \$relObj) {
                if (\$relObj !== \$this) {// ensure that we don't try to copy a reference to ourselves
                    \$copyObj->add" . $fk->getIdentifierReversed() . "(\$relObj->copy(\$deepCopy));
                }
            }";
                } else {
                    $script .= "
            foreach (\$this->get" . $this->getRefFKPhpNameAffix($fk, true) . "() as \$relObj) {
                \$copyObj->add" . $fk->getIdentifierReversed() . "(\$relObj->copy(\$deepCopy));
            }";
                }
                // HL: commenting out close of self-referential check
                // } /* if tblFK != table */
            }
            $script .= "
        }\n";
        } /* if (count referrers > 0 ) */

        $script .= "
        if (\$makeNew) {
            \$copyObj->setNew(true);";

        // Note: we're no longer resetting non-autoincrement primary keys to default values
        // due to: http://propel.phpdb.org/trac/ticket/618
        foreach ($autoIncCols as $col) {
            $coldefval = $col->getPhpDefaultValue();
            $coldefval = $coldefval === null ? 'null' : var_export($coldefval, true);
            $script .= "
            \$copyObj->set" . $col->getPhpName() . "($coldefval); // this is a auto-increment column, so set to default value";
        }
        $script .= "
        }
    }\n";
    }

    /**
     * Adds clear method
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addClear(string &$script): void
    {
        $table = $this->getTable();

        $script .= "
    /**
     * Clears the current object, sets all attributes to their default values and removes
     * outgoing references as well as back-references (from other objects to this one. Results probably in a database
     * change of those foreign objects when you call `save` there).
     *
     * @return \$this
     */
    public function clear()
    {";

        $hasFkBackReference = array_any($table->getForeignKeys(), fn (ForeignKey $fk) => !$fk->isOneToOne());
        if ($hasFkBackReference) {
            $this->referencedClasses->registerFunction('assert');
            $ownStubClassName = $this->getObjectClassName();
            $script .= "
        assert(\$this instanceof $ownStubClassName);";
        }

        foreach ($table->getForeignKeys() as $fk) {
            $attribute = '$this->' . $this->getFKVarName($fk);
            $relationIdentifier = $fk->getIdentifierReversed();
            $removeMethodCall = $fk->isOneToOne()
                ? "set{$relationIdentifier}(null)"
                : "remove{$relationIdentifier}(\$this)";

            $script .= "
        if ($attribute !== null) {
            {$attribute}->$removeMethodCall;
        }";
        }

        foreach ($this->columnCodeProducers as $columnCodeProducer) {
            $script .= $columnCodeProducer->getClearValueStatement();
        }

        $script .= "
        \$this->alreadyInSave = false;
        \$this->clearAllReferences();";

        if ($this->hasDefaultValues()) {
            $script .= "
        \$this->applyDefaultValues();";
        }

        $script .= "
        \$this->resetModified();
        \$this->setNew(true);
        \$this->setDeleted(false);

        return \$this;
    }\n";
    }

    /**
     * Adds clearAllReferences() method which resets all the collections of referencing
     * fk objects.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addClearAllReferences(string &$script): void
    {
        $methodBodyCode = $this->buildClearAllReferencesBodyCode();
        if ($methodBodyCode) {
            $methodBodyCode .= "\n";
        }

        $script .= "
    /**
     * Resets all references and back-references to other model objects or collections of model objects.
     *
     * This method is used to reset all php object references (not the actual reference in the database).
     * Necessary for object serialisation.
     *
     * @param bool \$deep Whether to also clear the references on all referrer objects.
     *
     * @return static
     */
    public function clearAllReferences(bool \$deep = false): static
    {{$methodBodyCode}
        return \$this;
    }\n";
    }

    /**
     * @return string
     */
    protected function buildClearAllReferencesBodyCode(): string
    {
        $clearRelationReferencesCode = '';
        $vars = [];

        foreach ($this->incomingRelationCodeProducers as $producer) {
            $vars[] = $producer->addClearReferencesCode($clearRelationReferencesCode);
        }

        foreach ($this->crossRelationCodeProducers as $producer) {
            $vars[] = $producer->addClearReferencesCode($clearRelationReferencesCode);
        }

        $methodBodyCode = '';
        if ($clearRelationReferencesCode) {
            $methodBodyCode .= "
        if (\$deep) {{$clearRelationReferencesCode}
        }\n";
        }

        $this->applyBehaviorModifier('objectClearReferences', $methodBodyCode, '        ');

        foreach ($vars as $varName) {
            $methodBodyCode .= "
        \$this->$varName = null;";
        }

        foreach ($this->fkRelationCodeProducers as $producer) {
            $vars[] = $producer->addClearReferencesCode($methodBodyCode);
        }

        return $methodBodyCode;
    }

    /**
     * Adds a magic __toString() method if a string column was defined as primary string
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addPrimaryString(string &$script): void
    {
        foreach ($this->getTable()->getColumns() as $column) {
            if ($column->isPrimaryString()) {
                $script .= "
    /**
     * Return the string representation of this object
     *
     * @return string The value of the '{$column->getName()}' column
     */
    public function __toString(): string
    {
        return (string)\$this->get{$column->getPhpName()}();
    }\n";

                return;
            }
        }
        // no primary string column, falling back to default string format
        $script .= "
    /**
     * Return the string representation of this object
     *
     * @return string
     */
    public function __toString()
    {
        return (string)\$this->exportTo(" . $this->getTableMapClassName() . "::DEFAULT_STRING_FORMAT);
    }\n";
    }

    /**
     * Adds a magic __call() method.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addMagicCall(string &$script): void
    {
        $behaviorCallScript = '';
        $this->applyBehaviorModifier('objectCall', $behaviorCallScript, '        ');

        $this->declareGlobalFunction('strpos', 'substr', 'lcfirst');

        $script .= $this->renderLocalTemplate('methodMagicCallTemplate', [
            'behaviorCallScript' => $behaviorCallScript,
            'hasGenericMutators' => $this->isAddGenericMutators(),
        ]);
    }

    /**
     * @param string $script
     *
     * @return void
     */
    protected function addWriteResource(string &$script)
    {
        $this->declareClass('\RuntimeException');
        $this->declareGlobalFunction('fopen', 'fwrite', 'is_bool', 'is_string', 'rewind');

        $script .= $this->renderLocalTemplate('writeResourceTemplate');
    }

    /**
     * @param string $script
     *
     * @return void
     */
    protected function addCreateFromFilter(string &$script): void
    {
        $this->declareClass(FilterCollector::class);
        $table = $this->getTable();
        $objectVar = '$' . lcfirst($table->getPhpName());

        $script .= "
    /**
     * @param \Propel\Runtime\ActiveQuery\FilterExpression\FilterCollector \$filterCollector
     *
     * @return static
     */
    public static function createFromFilters(FilterCollector \$filterCollector)
    {
        $objectVar = new static();
        foreach (\$filterCollector->getColumnFilters() as \$filter) {
            \$columnIdentifier = \$filter->getLocalColumnName(false);
            \$value = \$filter->getValue();

            match (\$columnIdentifier) {";
        foreach ($this->columnCodeProducers as $columnCodeProducer) {
            $column = $columnCodeProducer->getColumn();
            $columnName = $column->getFullyQualifiedName(true);
            $cfc = $column->getPhpName();
            $valueExpression = $columnCodeProducer->buildCreateFromFilterValueExpression('$value');

            $script .= "
                '$columnName' => {$objectVar}->set$cfc($valueExpression),";
        }
        $script .= "
                default => null
            };
        }

        return $objectVar;
    }\n";
    }

    /**
     * @param string $script
     *
     * @return void
     */
    protected function addArraySerializationMethods(string &$script): void
    {
        $this->declareGlobalFunction('implode', 'explode', 'substr', 'trim');
        $script .= $this->renderLocalTemplate('arraySerializationMethodsTemplate');
    }
}
