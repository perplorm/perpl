<?php

declare(strict_types = 1);

namespace Propel\Generator\Builder\Om\ObjectBuilder\ColumnTypes;

use Propel\Generator\Builder\Om\AbstractSubsectionCodeProducer;
use Propel\Generator\Builder\Om\ObjectBuilder;
use Propel\Generator\Model\Column;
use Propel\Generator\Model\Datatype\ColumnType;
use Propel\Generator\Platform\OraclePlatform;
use Propel\Runtime\Util\UuidConverter;
use function array_intersect;
use function assert;
use function explode;
use function settype;
use function str_starts_with;
use function var_export;

/**
 * @extends \Propel\Generator\Builder\Om\AbstractSubsectionCodeProducer<\Propel\Generator\Builder\Om\ObjectBuilder>
 */
class ColumnCodeProducer extends AbstractSubsectionCodeProducer
{
    /**
     * @var \Propel\Generator\Model\Column
     */
    protected Column $column;

    /**
     * @param \Propel\Generator\Model\Column $column
     * @param \Propel\Generator\Builder\Om\ObjectBuilder $builder
     */
    public function __construct(Column $column, ObjectBuilder $builder)
    {
        parent::__construct($builder->getTable(), $builder);
        $this->column = $column;
    }

    /**
     * @return \Propel\Generator\Model\Column
     */
    public function getColumn(): Column
    {
        return $this->column;
    }

    /**
     * @param string $prefix
     * @param string|null $suffix
     *
     * @return string
     */
    protected function getAttributeName(string $prefix = '$this->', string|null $suffix = null): string
    {
        return $prefix . $this->column->getLowercasedName() . ($suffix ?? '');
    }

    /**
     * @return string
     */
    protected function getQualifiedTypeString(): string
    {
        return $this->column->resolveQualifiedType();
    }

    /**
     * Adds variables that store column values.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    public function addColumnAttributes(string &$script): void
    {
        $this->addDefaultColumnAttribute($script);
    }

    /**
     * @param string $script
     * @param string|null $columnDocType
     *
     * @return void
     */
    public function addDefaultColumnAttribute(string &$script, ?string $columnDocType = null): void
    {
        $columnName = $this->column->getLowercasedName();
        $description = "Value of [$columnName] field.{$this->getColumnDescriptionDoc()}{$this->getDefaultValueDescription()}";
        $docType = $columnDocType ?? $this->getQualifiedTypeString();
        $script .= $this->buildDeclareColumnCode($columnName, $description, $docType);
    }

    /**
     * @param string $columnName
     * @param string $description
     * @param string $docType
     *
     * @return string
     */
    protected function buildDeclareColumnCode(string $columnName, string $description, string $docType): string
    {
        $declareType = $this->getBuildProperty('generator.objectModel.typeColumnDataFields')
            && !array_intersect(explode('|', $docType), ['resource', 'mixed']);
        $handleGenericDeclaration = $declareType && $this->referencedClasses->isGenericTypeDeclaration($docType);

        $docTypeDeclaration = ($declareType && !$handleGenericDeclaration) ? '' : "
     *
     * @var $docType|null";

        if (!$declareType) {
            $columnDeclaration = "\${$columnName}";
        } else {
            $typeDeclaration = $this->referencedClasses->resolveTypeDeclarationFromDocType($docType);
            $columnDeclaration = "$typeDeclaration|null \${$columnName} = null";
        }

        return "
    /**
     * {$description}{$docTypeDeclaration}
     */
    protected $columnDeclaration;\n";
    }

    /**
     * @return string
     */
    protected function getDefaultValueDescription(): string
    {
        $defaultValue = $this->column->getDefaultValue();
        if (!$defaultValue) {
            return '';
        }
        $defaultValueDescription = $defaultValue->isExpression()
            ? '(expression) ' . (string)$defaultValue->getValue()
            : $this->getDefaultValueString();

        return "
     *
     * Note: this column has a database default value of: $defaultValueDescription";
    }

    /**
     * @return string
     */
    protected function getColumnDescriptionDoc(): string
    {
        $description = $this->column->getDescription();

        return !$description ? '' : "
     *
     * {$description}";
    }

    /**
     * @see ObjectBuilder::addBuildCriteriaBody()}
     * @see ObjectBuilder::addDoInsertBodyRaw()}
     *
     * @param bool $applyDatabaseConversion Convert PHP value into database representation (where applicable).
     *
     * @return string
     */
    public function getAccessValueStatement(bool $applyDatabaseConversion = true): string
    {
        $attribute = $this->getAttributeName();

        if ($this->column->isUuidBinaryType() && $applyDatabaseConversion) {
            $uuidSwapFlag = $this->builder->getUuidSwapFlagLiteral();

            return "UuidConverter::uuidToBin($attribute, $uuidSwapFlag)";
        }

        if ($this->column->isPhpBackedEnumType()) {
            return "{$attribute}?->value";
        }

        if ($this->column->isPhpUnitEnumType()) {
            return "{$attribute}?->name";
        }

        return $attribute;
    }

    /**
     * Build statement used in Model::hydrate()
     *
     * @see ObjectBuilder::addHydrateBody()}
     *
     * @param string $valueVariable
     *
     * @return string
     */
    public function getHydrateStatement(string $valueVariable): string
    {
        $col = $this->column;
        $attribute = $this->getAttributeName();

        if ($col->getColumnType() === ColumnType::CLOB_EMU && $this->getPlatform() instanceof OraclePlatform) {
            // PDO_OCI returns a stream for CLOB objects, while other PDO adapters return a string...
            $this->declareGlobalFunction('stream_get_contents');

            return "
            $attribute = stream_get_contents($valueVariable);";
        } elseif ($col->isUuidBinaryType()) {
            $this->declareClasses(UuidConverter::class);
            $this->declareGlobalFunction('is_resource', 'stream_get_contents');
            $uuidSwapFlag = $this->builder->getUuidSwapFlagLiteral();

            return "
            if (is_resource($valueVariable)) {
                $valueVariable = stream_get_contents($valueVariable);
            }
            $attribute = UuidConverter::binToUuid($valueVariable, $uuidSwapFlag);";
        } elseif ($col->isPhpPrimitiveType()) {
            $className = $col->getPhpType();

            return "
            $attribute = $valueVariable !== null ? ($className)$valueVariable : null;";
        } elseif ($col->isPhpBackedEnumType()) {
            $enumClassName = $this->declareClass($col->getPhpType());

            return "
            $attribute = ($valueVariable === null) ? null : $enumClassName::from($valueVariable);";
        } elseif ($col->isPhpUnitEnumType()) {
            $enumClassName = $this->declareClass($col->getPhpType());

            return "
            if ($valueVariable !== null && !defined(\"$enumClassName::{$valueVariable}\")) {
                throw new PropelException(\"Cannot hydrate model field `{$col->getName()}`: DB value `$valueVariable` is not in enum $enumClassName\");
            }
            $attribute = ($valueVariable === null) ? null : $enumClassName::{$valueVariable};";
        } elseif ($col->isPhpObjectType()) {
            $constructor = $this->declareClass($col->getPhpType());

            return "
            $attribute = ($valueVariable === null) ? null : new $constructor($valueVariable);";
        } else {
            return "
            $attribute = $valueVariable;";
        }
    }

    /**
     * Build statement used in Model::clear()
     *
     * @see ObjectBuilder::addClear()}
     *
     * @return string
     */
    public function getClearValueStatement(): string
    {
        $attribute = $this->getAttributeName();

        return "
        $attribute = null;";
    }

    /**
     * Build statement used in Model::applyDefaultValues()
     *
     * @see ObjectBuilder::addApplyDefaultValuesBody()}
     *
     * @return string
     */
    public function getApplyDefaultValueStatement(): string
    {
        $attribute = $this->getAttributeName();
        $defaultValue = $this->buildStatementToInitDefaultValue();

        return "
        $attribute = $defaultValue;";
    }

    /**
     * @return string
     */
    protected function buildStatementToInitDefaultValue(): string
    {
        $defaultValue = $this->getDefaultValueString();
        if (!$this->column->isPhpObjectType() || $this->column->isPhpEnumType()) {
            return $defaultValue;
        }

        $className = $this->declareClass($this->column->getPhpType());

        return "new $className($defaultValue)";
    }

    /**
     * Returns the type-casted and stringified default value for the specified
     * Column. This only works for scalar default values currently.
     *
     * @return string
     */
    public function getDefaultValueString(): string
    {
        $defaultValue = $this->column->getPhpDefaultValue();
        if ($defaultValue === null) {
            return 'null';
        }
        if ($this->column->isPhpPrimitiveType()) {
            settype($defaultValue, $this->column->getPhpType());
        }

        if ($this->column->isPhpEnumType()) {
            return $this->buildEnumAccessExpression();
        }

        return var_export($defaultValue, true);
    }

    /**
     * Build enum access like `ColorEnum::Red`.
     *
     * @return string
     */
    protected function buildEnumAccessExpression(): string
    {
        assert($this->column->isPhpEnumType());

        $qualifiedEnumClassName = $this->column->getPhpType();
        $localEnumClassName = $this->declareClass($qualifiedEnumClassName);
        $phpDefaultValue = $this->column->getPhpDefaultValue();

        $enumCase = $this->column->isPhpBackedEnumType()
            ? $qualifiedEnumClassName::from($phpDefaultValue)->name
            : $phpDefaultValue;

        return "$localEnumClassName::$enumCase";
    }

    /**
     * Build statement to check if current value is the default value.
     *
     * @see ObjectBuilder::addHasOnlyDefaultValuesBody()
     *
     * @return string
     */
    public function getIsDefaultValueStatement(): string
    {
        $attribute = $this->getAttributeName();
        $defaultValueString = $this->buildStatementToInitDefaultValue();

        $equals = str_starts_with($defaultValueString, 'new ')
            ? '==' // allow object-comparison for custom PHP types
            : '===';

        return "$attribute $equals $defaultValueString";
    }

    /**
     * @return string
     */
    protected function getAccessorParams(): string
    {
        return $this->column->isLazyLoad() ? '$con' : '';
    }

    /**
     * Calls methods to build getter.
     *
     * Method is final to allow decorators.
     *
     * @param string $script
     *
     * @return void
     */
    final public function addAccessor(string &$script): void
    {
        $this->addAccessorComment($script);
        $this->addAccessorOpen($script);
        $this->addAccessorBody($script);
        $this->addAccessorClose($script);
        $this->addAccessorAddition($script);
    }

    /**
     * Add the comment for a default accessor method (a getter).
     *
     * @param string $script
     * @param string $additionalParam injected from outer class (lazy load)
     *
     * @return void
     */
    protected function addAccessorComment(string &$script, string $additionalParam = ''): void
    {
        $clo = $this->column->getLowercasedName();

        $returnType = $this->getQualifiedTypeString();

        $script .= "
    /**
     * Get the [$clo] column value.{$this->getColumnDescriptionDoc()}{$additionalParam}
     *
     * @return {$returnType}|null
     */";
    }

    /**
     * Adds the function declaration for a default accessor.
     *
     * @param string $script
     * @param string $additionalParam injected from outer class (lazy load)
     *
     * @return void
     */
    protected function addAccessorOpen(string &$script, string $additionalParam = ''): void
    {
        $columnName = $this->column->getPhpName();
        $visibility = $this->column->getAccessorVisibility();

        $script .= "
    $visibility function get$columnName($additionalParam)
    {";
    }

    /**
     * Adds the function body for a default accessor method.
     *
     * @param string $script
     *
     * @return void
     */
    protected function addAccessorBody(string &$script): void
    {
        $clo = $this->column->getLowercasedName();
        $script .= "
        return \$this->$clo;";
    }

    /**
     * Adds the function close for a default accessor method.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addAccessorClose(string &$script): void
    {
        $script .= "
    }\n";
    }

    /**
     * Hook for child classes.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addAccessorAddition(string &$script): void
    {
    }

    /**
     * Calls methods to build setter.
     *
     * Method is final to allow decorators.
     *
     * @param string $script
     *
     * @return void
     */
    final public function addMutator(string &$script): void
    {
        $this->addMutatorComment($script);
        $this->addMutatorMethodHeader($script);
        $this->addMutatorBody($script);
        $this->addMutatorBodyRelationsCode($script);
        $this->addMutatorClose($script);
        $this->addMutatorAddition($script);
    }

    /**
     * Adds the comment for a mutator.
     *
     * @param string $script
     *
     * @return void
     */
    public function addMutatorComment(string &$script): void
    {
        $clo = $this->column->getLowercasedName();
        $type = $this->getQualifiedTypeString() . '|null';

        $script .= "
    /**
     * Set the value of [$clo] column.{$this->getColumnDescriptionDoc()}
     *
     * @param $type \$v New value
     *
     * @return \$this
     */";
    }

    /**
     * Adds the mutator function declaration.
     *
     * @param string $script
     *
     * @return void
     */
    public function addMutatorMethodHeader(string &$script): void
    {
        $columnName = $this->column->getPhpName();
        $visibility = $this->getTable()->isReadOnly() ? 'protected' : $this->column->getMutatorVisibility();

        $typeHint = '';
        $null = '';

        if ($this->column->getTypeHint()) {
            $typeHint = $this->column->getTypeHint();
            if ($typeHint !== 'array') {
                $typeHint = $this->declareClass($typeHint);
            }

            $typeHint .= ' ';

            if (!$this->column->isNotNull()) {
                $typeHint = '?' . $typeHint;
                $null = ' = null';
            }
        }

        $script .= "
    $visibility function set$columnName($typeHint\$v$null)
    {";
    }

    /**
     * Adds the mutator open body part.
     *
     * @param string $script
     *
     * @return void
     */
    protected function addMutatorBody(string &$script): void
    {
        $clo = $this->column->getLowercasedName();

        if ($this->column->isPhpPrimitiveType()) {
            $type = $this->column->getPhpType();
            $script .= "
        if (\$v !== null) {
            \$v = ($type)\$v;
        }\n";
        }

        $columnConstant = $this->builder->getColumnConstant($this->column);
        $script .= "
        if (\$this->$clo !== \$v) {
            \$this->$clo = \$v;
            \$this->modifiedColumns[$columnConstant] = true;
        }\n";
    }

    /**
     * @param string $script
     *
     * @return void
     */
    protected function addMutatorBodyRelationsCode(string &$script): void
    {
        $table = $this->getTable();
        if ($this->column->isForeignKey()) {
            foreach ($this->column->getForeignKeys() as $fk) {
                $tblFK = $table->getDatabase()->getTable($fk->getForeignTableName());
                $colFK = $tblFK->getColumn($fk->getMappedForeignColumn($this->column->getName()));

                if (!$colFK) {
                    continue;
                }
                $attributeName = $this->builder->getFKVarName($fk);

                $script .= "
        if (\$this->$attributeName !== null && \$this->{$attributeName}->get{$colFK->getPhpName()}() !== \$v) {
            \$this->$attributeName = null;
        }\n";
            }
        }

        foreach ($this->column->getReferrers() as $refFK) {
            $tblFK = $this->getDatabase()->getTable($refFK->getForeignTableName());
            if ($tblFK->getName() === $table->getName()) {
                continue;
            }
            foreach ($this->column->getForeignKeys() as $fk) {
                $tblFK = $table->getDatabase()->getTable($fk->getForeignTableName());
                $colFK = $tblFK->getColumn($fk->getMappedForeignColumn($this->column->getName()));

                if ($refFK->isLocalPrimaryKey()) {
                    $varName = $this->builder->getPKRefFKVarName($refFK);
                    $script .= "
        // update associated " . $tblFK->getPhpName() . "
        if (\$this->$varName !== null) {
            \$this->{$varName}->set" . $colFK->getPhpName() . "(\$v);
        }\n";
                } else {
                    $collName = $this->builder->getRefFKCollVarName($refFK);
                    $script .= "

        // update associated " . $tblFK->getPhpName() . "
        if (\$this->$collName !== null) {
            foreach (\$this->$collName as \$referrerObject) {
                    \$referrerObject->set" . $colFK->getPhpName() . "(\$v);
                }
            }\n";
                }
            }
        }
    }

    /**
     * Adds the close for the mutator close
     *
     * @see addMutatorClose()
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addMutatorClose(string &$script): void
    {
        $script .= "
        return \$this;
    }\n";
    }

    /**
     * Hook for child classes.
     *
     * @param string $script The script will be modified in this method.
     *
     * @return void
     */
    protected function addMutatorAddition(string &$script): void
    {
    }

    /**
     * @see \Propel\Generator\Builder\Om\ObjectBuilder::addCreateFromFilter()
     *
     * @param string $valueExpression The variable expression holding the value (i.e. '$value')
     *
     * @return string
     */
    public function buildCreateFromFilterValueExpression(string $valueExpression): string
    {
        if ($this->column->isPhpEnumType()) {
            $qualifiedEnumClassName = $this->column->getPhpType();
            $localEnumClassName = $this->declareClass($qualifiedEnumClassName);
            $accessor = $this->column->isPhpBackedEnumType() ? "from($valueExpression)" : $valueExpression;

            return "{$localEnumClassName}::$accessor";
        }

        return $valueExpression;
    }
}
