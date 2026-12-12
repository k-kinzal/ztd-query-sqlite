<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Sql\Analysis;

use SqlSemantics\Binding\Field;
use SqlSemantics\Nullability;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Schema\UniqueConstraint;
use SqlSemantics\TypeHint;
use ZtdQuery\Schema\TableDefinition;

/**
 * Describes the relations a ZTD session holds as SQL Semantics declarations.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class TableDeclarations
{
    /**
     * The columns every SQLite rowid table answers to without declaring them.
     */
    private const ROWID_COLUMNS = ['rowid', '_rowid_', 'oid'];

    /**
     * Declares a table from the definition the session holds for it.
     */
    public function fromDefinition(string $name, TableDefinition $definition): TableDeclaration
    {
        $notNull = array_fill_keys($definition->notNullColumns, true);
        $primaryKey = array_fill_keys($definition->primaryKeys, true);
        $columns = [];
        foreach ($definition->columns as $column) {
            $columns[] = new ColumnDeclaration(
                $column,
                TypeHint::fromDeclaredType($definition->columnTypes[$column] ?? null),
                isset($notNull[$column]) ? Nullability::NonNull : Nullability::Nullable,
                hasDefault: isset($definition->columnDefaults[$column]),
                generated: isset($definition->generatedExpressions[$column]),
                primaryKey: isset($primaryKey[$column]),
            );
        }
        $unique = [];
        foreach ($definition->uniqueConstraints as $constraint => $constraintColumns) {
            $unique[] = new UniqueConstraint($constraint, $constraintColumns);
        }

        return new TableDeclaration(
            new QualifiedName(null, $name),
            RelationKind::BaseTable,
            $columns,
            implicitColumns: self::ROWID_COLUMNS,
            primaryKey: $definition->primaryKeys,
            uniqueConstraints: $unique,
        );
    }

    /**
     * Declares a table known only from shadow rows; columns no row holds may still exist.
     *
     * @param list<string> $columns
     */
    public function fromColumns(string $name, array $columns): TableDeclaration
    {
        return new TableDeclaration(
            new QualifiedName(null, $name),
            RelationKind::BaseTable,
            array_map(static fn (string $column): ColumnDeclaration => new ColumnDeclaration($column, TypeHint::unknown()), $columns),
            complete: false,
            implicitColumns: self::ROWID_COLUMNS,
        );
    }

    /**
     * Declares a view from the result columns of its query.
     *
     * @param list<Field> $fields
     */
    public function fromViewFields(string $name, array $fields, bool $complete): TableDeclaration
    {
        $columns = [];
        foreach ($fields as $field) {
            if ($field->name === null) {
                $complete = false;
                continue;
            }
            $columns[] = new ColumnDeclaration($field->name, $field->type, $field->nullability);
        }

        return new TableDeclaration(new QualifiedName(null, $name), RelationKind::View, $columns, complete: $complete);
    }
}
