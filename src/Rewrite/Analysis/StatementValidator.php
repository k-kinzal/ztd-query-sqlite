<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Analysis;

use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Platform\Sqlite\Statement;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnknownSchemaException;

/**
 * ZTD's rule for refusing a statement it simulates.
 *
 * SQL Semantics reports what in a statement it cannot bind against the relations the session holds; it does not
 * say whether SQLite accepts the statement. That decision is ZTD's. A simulated write or schema change never
 * reaches SQLite, so nothing else would refuse it: when the analysis cannot bind such a statement against the
 * session's relations, ZTD refuses it, because SQLite holding the same tables could not bind it either.
 *
 * A read reaches SQLite, which decides for itself; only a table the session does not know is reported for it,
 * under the unknown-schema policy.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class StatementValidator
{
    /**
     * Rejects a read naming a table the session does not know.
     *
     * @throws UnknownSchemaException When the statement reads a table the session does not hold.
     */
    public function assertKnownTables(Statement $statement, string $sql): void
    {
        foreach ($this->errors($statement) as $error) {
            if ($error->code === DiagnosticCode::UnknownTable) {
                throw new UnknownSchemaException($sql, $this->missingTable($statement), 'table');
            }
        }
    }

    /**
     * Refuses an INSERT into a table the session does not know, under the unknown-schema policy, where the
     * analysis cannot tell.
     *
     * A session that knows no relation gives an open context, in which every name is taken to exist, so the
     * analysis reports no unknown table there. It holds no table at all, though, so every insert is into a table
     * it does not know, and the database refuses one whatever its form: with the policy to pass it through, the
     * database refuses it itself. Where the session knows its relations, assertValid() reports the unknown target.
     *
     * @param bool $knowsRelations Whether the session knows any relation, as {@see SessionCatalog::knowsRelations()} says
     *
     * @throws UnknownSchemaException When the statement inserts into a table in a session that knows none.
     */
    public function assertInsertable(Statement $statement, string $sql, bool $knowsRelations): void
    {
        foreach ($statement->writeClauses() as $clause) {
            if ($clause instanceof InsertClause && !$knowsRelations) {
                throw new UnknownSchemaException($sql, $clause->target->name->name, 'table');
            }
        }
    }

    /**
     * Refuses a simulated write or schema change at the first error the analysis reports.
     *
     * Every kind of error is listed, so that a kind SQL Semantics adds is a decision ZTD has to make.
     *
     * @throws UnknownSchemaException When the first error is a table the session does not hold.
     * @throws InvalidStatementException When the first error is any other.
     */
    public function assertValid(Statement $statement, string $sql): void
    {
        $error = $this->errors($statement)[0] ?? null;
        if ($error === null) {
            return;
        }

        throw match ($error->code) {
            DiagnosticCode::UnknownTable => new UnknownSchemaException($sql, $this->missingTable($statement), 'table'),
            DiagnosticCode::AmbiguousTable,
            DiagnosticCode::UnknownColumn,
            DiagnosticCode::AmbiguousColumn,
            DiagnosticCode::DuplicateColumn,
            DiagnosticCode::ColumnCountMismatch,
            DiagnosticCode::InvalidOrdinal,
            DiagnosticCode::DuplicateAlias,
            DiagnosticCode::GeneratedColumnWrite,
            DiagnosticCode::NonUpdatableTarget,
            DiagnosticCode::UnknownDeleteTarget,
            DiagnosticCode::InvalidRecursion => new InvalidStatementException($sql, $error->code->value, $error->message),
        };
    }

    /**
     * Rejects a statement ZTD does not simulate when it names a table that does not exist.
     *
     * Such a statement is never passed to the database, so the unknown-schema policy does not apply to it.
     *
     * @throws InvalidStatementException When the statement names a table the session does not hold.
     */
    public function assertNoMissingTable(Statement $statement, string $sql): void
    {
        foreach ($this->errors($statement) as $error) {
            if ($error->code === DiagnosticCode::UnknownTable) {
                throw new InvalidStatementException($sql, $error->code->value, $error->message);
            }
        }
    }

    /**
     * Returns the error diagnostics in the order the analysis found them.
     *
     * @return list<Diagnostic>
     */
    public function errors(Statement $statement): array
    {
        return array_values(array_filter(
            $statement->diagnostics(),
            static fn (Diagnostic $diagnostic): bool => $diagnostic->severity === DiagnosticSeverity::Error,
        ));
    }

    /**
     * Returns the name of the first table reference that resolves to no relation.
     */
    public function missingTable(Statement $statement): string
    {
        foreach ($statement->tableReferences() as $reference) {
            if ($reference->resolution === TableResolutionKind::Missing) {
                return $reference->name->name;
            }
        }

        return '';
    }
}
