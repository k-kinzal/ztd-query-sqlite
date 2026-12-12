<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Shadow;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\Span;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\TokenDecoder;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;

/**
 * Evaluates full-text matches on shadowed FTS5 tables over the shadow rows.
 *
 * `table MATCH 'query'`, `table = 'query'` and `column MATCH 'query'` need the FTS5 index of the physical table,
 * which a shadow CTE does not have. Each is replaced by a case-insensitive containment test of the query text in
 * the matched columns, so the shadow rows are searched instead.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class FullTextMatches
{
    private SqliteIdentifierQuoter $quoter;

    /**
     * Binds the shadowed relations.
     */
    public function __construct(private ShadowRelations $relations)
    {
        $this->quoter = new SqliteIdentifierQuoter();
    }

    /**
     * Returns the edits that replace each full-text match on a shadowed table.
     *
     * A name the analysis resolves to a declared column is that column: `column MATCH query` searches it, and
     * `column = query` is a comparison left as written. Any other name may stand for a whole table.
     *
     * @param list<TableReference> $shadowed
     * @return list<array{Span, string}>
     */
    public function edits(Statement $statement, SourceText $source, array $shadowed, StatementTokens $tokens): array
    {
        $edits = [];
        foreach ($tokens->nodes('expr') as $expression) {
            $operands = $this->operands($expression);
            if ($operands === null) {
                continue;
            }
            [$left, $right, $isMatch] = $operands;
            $column = $this->columnDocument($statement, $source, StatementTokens::span($left));
            $document = match (true) {
                $column !== null => $isMatch ? $column : null,
                default => $this->tableDocument(TokenDecoder::name($left), $shadowed),
            };
            if ($document === null) {
                continue;
            }
            $span = StatementTokens::span($expression);
            $needle = 'LOWER(NULLIF(TRIM(CAST((' . $source->slice(StatementTokens::span($right)) . ') AS TEXT)), \'\'))';
            $edits[] = [$span, "(INSTR(LOWER($document), $needle) > 0)"];
        }

        return $edits;
    }

    /**
     * Reads `name MATCH query` or `name = query`, where the name is one identifier and the query a string or parameter.
     *
     * @return array{Token, Node, bool}|null The name, the query and whether the operator is MATCH
     */
    public function operands(Node $expression): ?array
    {
        $children = $expression->children;
        if (count($children) !== 3 || !$children[0] instanceof Node || !$children[2] instanceof Node) {
            return null;
        }
        $operator = $children[1];
        $isMatch = $operator instanceof Node && $operator->name === 'likeop' && ($operator->tokens()[0] ?? null)?->name === 'MATCH';
        if (!$isMatch && !($operator instanceof Token && $operator->name === 'EQ')) {
            return null;
        }
        $name = $children[0]->children;
        $query = $children[2]->tokens();
        if (count($name) !== 1 || !$name[0] instanceof Token || $name[0]->name !== 'ID') {
            return null;
        }
        if (count($query) !== 1 || !in_array($query[0]->name, ['STRING', 'VARIABLE'], true)) {
            return null;
        }

        return [$name[0], $children[2], $isMatch];
    }

    /**
     * Returns the text of every column of the shadowed table the name stands for, or null when it names none.
     *
     * @param list<TableReference> $shadowed
     */
    public function tableDocument(string $name, array $shadowed): ?string
    {
        foreach ($shadowed as $reference) {
            if (strcasecmp($reference->effectiveName(), $name) !== 0) {
                continue;
            }
            $columns = $this->relations->columns($reference->name->name);
            if ($columns === null || $columns === []) {
                return null;
            }
            $qualifier = $this->quoter->quote($reference->effectiveName());

            return implode(" || ' ' || ", array_map(
                fn (string $column): string => "COALESCE(CAST($qualifier.{$this->quoter->quote($column)} AS TEXT), '')",
                $columns,
            ));
        }

        return null;
    }

    /**
     * Returns the text of the column a name resolves to when it belongs to a shadowed table, or null otherwise.
     */
    public function columnDocument(Statement $statement, SourceText $source, Span $span): ?string
    {
        foreach ($statement->columnReferencesIn($span) as $column) {
            $table = $column->table?->name->name;
            if ($column->resolution !== ColumnResolutionKind::Declared || $table === null || $this->relations->columns($table) === null) {
                continue;
            }

            return 'COALESCE(CAST(' . $source->slice($column->span) . " AS TEXT), '')";
        }

        return null;
    }
}
