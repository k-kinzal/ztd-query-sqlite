<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Schema\Create;

use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\ReferentialAction as DeclaredAction;
use SqlSemantics\Schema\TableDeclaration;
use ZtdQuery\Platform\Sqlite\Schema\SqliteColumnTypeMapper;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\CheckExpressions;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\Key\ForeignKeyDefinition;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;
use ZtdQuery\Schema\Key\ReferentialAction;
use ZtdQuery\Schema\TableDefinition;

/**
 * The table definition ZTD keeps for a table SQL Semantics declared from its CREATE TABLE statement.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class DeclaredTable
{
    /**
     * Converts the table declaration of a CREATE TABLE statement, or returns null for one without columns.
     *
     * Defaults and generated expressions keep the text the statement wrote, parentheses included. The columns of a
     * STRICT table are declared strict.
     */
    public function definition(TableDeclaration $declaration, Statement $statement): ?TableDefinition
    {
        $tokens = new StatementTokens($statement);
        $sql = $statement->toString();
        if ($declaration->columns === []) {
            return null;
        }
        $columns = [];
        $types = [];
        $typed = [];
        $notNull = [];
        $defaults = [];
        $generated = [];
        $columnUnique = [];
        $strict = $this->isStrict($statement);
        foreach ($declaration->columns as $column) {
            $columns[] = $column->name;
            $declared = $column->type->declaredType;
            if ($declared !== null && $declared !== '') {
                $types[$column->name] = $declared;
                $typed[$column->name] = $this->typed($declared, $strict);
            }
            if ($column->nullability === Nullability::NonNull || $this->primaryKeyRejectsNull($declaration, $column->name, $declared, $strict)) {
                $notNull[] = $column->name;
            }
            if ($column->defaultSpan !== null) {
                $defaults[$column->name] = $tokens->parenthesized($column->defaultSpan)->slice($sql);
            }
            if ($column->generatedSpan !== null) {
                $generated[$column->name] = $tokens->parenthesized($column->generatedSpan)->slice($sql);
            }
            if ($column->unique) {
                $columnUnique[$column->name] = true;
            }
        }

        return new TableDefinition(
            $columns,
            $types,
            $declaration->primaryKey,
            $notNull,
            $this->uniqueConstraints($declaration, $columnUnique),
            $typed,
            $defaults,
            $this->identityStrategies($declaration, $types),
            $generated,
            $this->foreignKeys($declaration->foreignKeys),
            checkConstraints: (new CheckExpressions())->of($declaration, $statement),
        );
    }

    /**
     * Maps a declared type to its column declaration, strict when the table is STRICT.
     */
    public function typed(string $declared, bool $strict): ColumnDeclaration
    {
        $mapped = (new SqliteColumnTypeMapper())->map($declared);

        return $strict ? new ColumnDeclaration($mapped->family, $mapped->nativeType, true) : $mapped;
    }

    /**
     * Names column constraints `<column>_UNIQUE` and table constraints `unique_<n>`, leaving out one that only
     * repeats the primary key.
     *
     * @param array<string, true> $columnUnique
     * @return array<string, list<string>>
     */
    public function uniqueConstraints(TableDeclaration $declaration, array $columnUnique): array
    {
        $constraints = [];
        $index = 0;
        foreach ($declaration->uniqueConstraints as $constraint) {
            if ($constraint->columns === $declaration->primaryKey) {
                continue;
            }
            $single = count($constraint->columns) === 1 ? $constraint->columns[0] : null;
            if ($single !== null && isset($columnUnique[$single])) {
                unset($columnUnique[$single]);
                $constraints[$single . '_UNIQUE'] = [$single];
                continue;
            }
            $constraints['unique_' . $index++] = $constraint->columns;
        }

        return $constraints;
    }

    /**
     * Tells whether a column of the primary key refuses null.
     *
     * SQLite lets a rowid table hold null in its primary key, a long-standing quirk it keeps for compatibility; only
     * a `STRICT` table, a `WITHOUT ROWID` table and the rowid alias, a lone `INTEGER PRIMARY KEY`, refuse it.
     */
    public function primaryKeyRejectsNull(TableDeclaration $declaration, string $column, ?string $declared, bool $strict = false): bool
    {
        if (!in_array($column, $declaration->primaryKey, true)) {
            return false;
        }

        return $strict
            || $declaration->implicitColumns === []
            || (count($declaration->primaryKey) === 1 && strcasecmp($declared ?? '', 'INTEGER') === 0);
    }

    /**
     * Tells whether the statement declares a `STRICT` table.
     */
    public function isStrict(Statement $statement): bool
    {
        foreach ($statement->tree()->find('table_option') as $option) {
            foreach ($option->tokens() as $token) {
                if (strcasecmp($token->text, 'STRICT') === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Gives the rowid alias, a lone INTEGER primary key of a rowid table, the next value after the largest.
     *
     * @param array<string, string> $types
     * @return array<string, IdentityGenerationStrategy>
     */
    public function identityStrategies(TableDeclaration $declaration, array $types): array
    {
        if ($declaration->implicitColumns === [] || count($declaration->primaryKey) !== 1) {
            return [];
        }
        $column = $declaration->primaryKey[0];

        return strcasecmp($types[$column] ?? '', 'INTEGER') === 0 ? [$column => IdentityGenerationStrategy::MaxValue] : [];
    }

    /**
     * Converts the foreign keys, naming unnamed ones `foreign_<n>`.
     *
     * SQLite checks a key when the transaction commits only when it is `DEFERRABLE INITIALLY DEFERRED`; every other
     * timing, `NOT DEFERRABLE INITIALLY DEFERRED` included, is checked at each statement.
     *
     * @param list<ForeignKeyConstraint> $constraints
     * @return array<string, ForeignKeyDefinition>
     */
    public function foreignKeys(array $constraints): array
    {
        $foreignKeys = [];
        foreach ($constraints as $constraint) {
            if ($constraint->columns === []) {
                continue;
            }
            $name = $constraint->name ?? sprintf('foreign_%d', count($foreignKeys));
            $foreignKeys[$name] = new ForeignKeyDefinition(
                $constraint->columns,
                $constraint->referencedTable->name,
                $constraint->referencedColumns,
                self::action($constraint->onDelete),
                self::action($constraint->onUpdate),
                $constraint->deferrable && $constraint->initiallyDeferred,
            );
        }

        return $foreignKeys;
    }

    /**
     * Converts a referential action; an absent one is NO ACTION.
     */
    public static function action(?DeclaredAction $action): ReferentialAction
    {
        return match ($action) {
            DeclaredAction::Cascade => ReferentialAction::Cascade,
            DeclaredAction::Restrict => ReferentialAction::Restrict,
            DeclaredAction::SetNull => ReferentialAction::SetNull,
            DeclaredAction::SetDefault => ReferentialAction::SetDefault,
            DeclaredAction::NoAction, null => ReferentialAction::NoAction,
        };
    }
}
