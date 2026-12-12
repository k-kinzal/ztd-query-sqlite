<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Projection;

use SqlSemantics\Clause\UpsertAction;
use SqlSemantics\Clause\UpsertClause;
use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\Span;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Shadow\Mutation\UpsertMutationRow;

/**
 * Lets the database evaluate the DO UPDATE side of an upsert for each incoming row.
 *
 * Every incoming row is joined with the existing row it conflicts with, and each assigned expression and the
 * DO UPDATE predicate are evaluated against that pair: `excluded.column` reads the incoming row, and the target's
 * columns, bare or qualified by the table name, read the existing row. Subqueries keep their own names.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class UpsertProjection
{
    private const INCOMING = '__ztd_incoming';

    private const EXISTING = '__ztd_existing';

    private SqliteIdentifierQuoter $quoter;

    /**
     * Binds the statement the upsert belongs to.
     */
    public function __construct(private Statement $statement, private SourceText $source)
    {
        $this->quoter = new SqliteIdentifierQuoter();
    }

    /**
     * Wraps the SELECT of the incoming rows with the values the DO UPDATE side would write.
     *
     * Returns the SELECT unchanged when there is nothing to update or no key to find the existing row by.
     *
     * @param string|null $alias The name the INSERT gives its target, if any
     * @param list<string> $tableColumns
     * @param list<list<string>> $candidateKeys
     */
    public function of(WriteSelect $incoming, UpsertClause $upsert, string $table, ?string $alias, array $tableColumns, array $candidateKeys, ?int $scopeId): WriteSelect
    {
        if ($upsert->action !== UpsertAction::DoUpdate || $upsert->assignments === [] || $candidateKeys === []) {
            return $incoming;
        }
        $incomingAlias = $this->quoter->quote(self::INCOMING);
        $existingAlias = $this->quoter->quote(self::EXISTING);
        $conflict = $this->conflict($candidateKeys, $existingAlias, $incomingAlias);
        $selects = array_map(
            fn (string $column): string => $incomingAlias . '.' . $this->quoter->quote($column) . ' AS ' . $this->quoter->quote($column),
            $tableColumns,
        );
        $existing = 'FROM ' . $this->quoter->quote($table) . ' AS ' . $existingAlias . ' WHERE ' . $conflict . ' LIMIT 1';
        $codec = new UpsertMutationRow();
        foreach ($upsert->assignments as $index => $assignment) {
            $selects[] = '(SELECT ' . $this->bound($assignment->valueSpan, [$table, $alias ?? $table], $scopeId) . ' ' . $existing . ') AS ' . $this->quoter->quote($codec->valueColumn($index));
        }
        if ($upsert->whereSpan !== null) {
            $selects[] = '(SELECT ' . $this->bound($upsert->whereSpan, [$table, $alias ?? $table], $scopeId) . ' ' . $existing . ') AS ' . $this->quoter->quote($codec->predicateColumn());
        }

        return new WriteSelect('SELECT ' . implode(', ', $selects) . ' FROM (' . $incoming->select . ') AS ' . $incomingAlias, $incoming->ctes);
    }

    /**
     * Returns an expression of the DO UPDATE side with its column references bound to the incoming and existing rows.
     *
     * @param array{string, string} $target The target's table name and the name the statement reads it by
     */
    public function bound(Span $span, array $target, ?int $scopeId): string
    {
        $edits = [];
        foreach ($this->statement->columnReferencesIn($span) as $column) {
            if ($column->scopeId !== $scopeId) {
                continue;
            }
            $alias = match (true) {
                $column->qualifier === null,
                strcasecmp($column->qualifier, $target[0]) === 0,
                strcasecmp($column->qualifier, $target[1]) === 0 => self::EXISTING,
                strcasecmp($column->qualifier, 'excluded') === 0 => self::INCOMING,
                default => null,
            };
            if ($alias !== null) {
                $edits[] = [$column->span, $this->quoter->quote($alias) . '.' . $this->quoter->quote($column->name)];
            }
        }

        return '(' . $this->source->withEdits($edits)->slice($span) . ')';
    }

    /**
     * Renders the predicate under which an existing row conflicts with an incoming one: any candidate key matches.
     *
     * @param list<list<string>> $candidateKeys
     */
    public function conflict(array $candidateKeys, string $existingAlias, string $incomingAlias): string
    {
        $keys = [];
        foreach ($candidateKeys as $columns) {
            if ($columns === []) {
                continue;
            }
            $keys[] = '(' . implode(' AND ', array_map(
                fn (string $column): string => $existingAlias . '.' . $this->quoter->quote($column) . ' = ' . $incomingAlias . '.' . $this->quoter->quote($column),
                $columns,
            )) . ')';
        }

        return $keys === [] ? 'FALSE' : '(' . implode(' OR ', $keys) . ')';
    }
}
