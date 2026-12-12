<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Shadow;

use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\Span;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;

/**
 * The edits that let a statement read shadow CTEs where it named tables.
 *
 * A CTE answers to its bare name only. A reference that names the table with its schema, such as `main.users`
 * or `main.users.id`, is edited to name it without; an index hint on a shadowed table, which a CTE cannot carry,
 * is dropped; a full-text match on a shadowed FTS5 table is evaluated over the shadow rows instead.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class ShadowEdits
{
    /**
     * Binds the names of the shadowed relations.
     *
     * @param ShadowRelations $relations
     */
    public function __construct(private ShadowRelations $relations)
    {
    }

    /**
     * Returns the edits a statement needs to read the shadow relations it names.
     *
     * @return list<array{Span, string}>
     */
    public function of(Statement $statement, SourceText $source): array
    {
        $tokens = new StatementTokens($statement);
        $shadowed = $this->shadowedReferences($statement);
        $edits = [];
        foreach ($shadowed as $reference) {
            $edit = $this->unqualifiedTable($reference, $tokens);
            if ($edit !== null) {
                $edits[] = $edit;
            }
        }
        foreach ($statement->columnReferences() as $column) {
            $edit = $this->unqualifiedColumn($column, $tokens);
            if ($edit !== null) {
                $edits[] = $edit;
            }
        }

        return [
            ...$edits,
            ...$this->droppedIndexHints($shadowed, $statement, $tokens),
            ...(new FullTextMatches($this->relations))->edits($statement, $source, $shadowed, $tokens),
        ];
    }

    /**
     * Returns the references to relations the shadow holds, in every scope of the statement.
     *
     * @return list<TableReference>
     */
    public function shadowedReferences(Statement $statement): array
    {
        return array_values(array_filter(
            $statement->externalTableReferences(),
            fn (TableReference $reference): bool => $this->relations->has($reference->name->name),
        ));
    }

    /**
     * Drops the `schema.` prefix when a shadowed table is named with its schema, keeping the name as written.
     *
     * @return array{Span, string}|null
     */
    public function unqualifiedTable(TableReference $reference, StatementTokens $tokens): ?array
    {
        if ($reference->name->schema === null) {
            return null;
        }
        $within = $tokens->within($reference->span);
        if (count($within) < 3 || $within[1]->name !== 'DOT') {
            return null;
        }

        return [new Span($within[0]->offset, $within[2]->offset), ''];
    }

    /**
     * Drops the `schema.` prefix of `schema.table.column` when the column belongs to a shadowed relation.
     *
     * @return array{Span, string}|null
     */
    public function unqualifiedColumn(ColumnReference $column, StatementTokens $tokens): ?array
    {
        if ($column->qualifier === null) {
            return null;
        }
        $within = $tokens->within($column->span);
        if (count($within) !== 5 || $within[1]->name !== 'DOT' || $within[3]->name !== 'DOT') {
            return null;
        }
        $table = $column->table?->name->name;
        if ($table === null || !$this->relations->has($table)) {
            return null;
        }

        return [new Span($within[0]->offset, $within[2]->offset), ''];
    }

    /**
     * Drops the `INDEXED BY` and `NOT INDEXED` hints that follow a shadowed table.
     *
     * @param list<TableReference> $shadowed
     * @return list<array{Span, string}>
     */
    public function droppedIndexHints(array $shadowed, Statement $statement, StatementTokens $tokens): array
    {
        $edits = [];
        foreach ($tokens->nodes('indexed_by') as $hint) {
            $span = StatementTokens::span($hint);
            $hinted = null;
            foreach ($statement->tableReferences() as $reference) {
                if ($reference->span->end <= $span->start && ($hinted === null || $reference->span->end > $hinted->span->end)) {
                    $hinted = $reference;
                }
            }
            if ($hinted !== null && in_array($hinted, $shadowed, true)) {
                $edits[] = [$span, ''];
            }
        }

        return $edits;
    }
}
