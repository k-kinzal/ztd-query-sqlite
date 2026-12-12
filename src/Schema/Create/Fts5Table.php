<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Schema\Create;

use SqlParser\Parser\Node;
use SqlSemantics\Platform\Sqlite\Statement;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\TokenDecoder;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;
use ZtdQuery\Schema\TableDefinition;

/**
 * The table definition of an FTS5 virtual table: one TEXT column per column argument of the module.
 *
 * SQL Semantics declares a virtual table without columns, because only the module knows them. For FTS5 every
 * argument that is not an option (`name = value`) names a column, optionally followed by UNINDEXED.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class Fts5Table
{
    /**
     * Returns the definition of a `CREATE VIRTUAL TABLE ... USING fts5(...)` statement, or null for any other.
     */
    public function definition(Statement $statement): ?TableDefinition
    {
        $tokens = new StatementTokens($statement);
        $create = $tokens->nodes('create_vtab')[0] ?? null;
        $module = $create === null ? null : (array_values(array_filter($create->children, static fn ($child): bool => $child instanceof Node && $child->name === 'nm'))[1] ?? null);
        if ($module === null || strcasecmp(TokenDecoder::name($module->tokens()[0]), 'fts5') !== 0) {
            return null;
        }
        $columns = [];
        foreach ($this->arguments($tokens->nodes('vtabarglist')[0] ?? null) as $argument) {
            $words = $argument->tokens();
            if (($words[1] ?? null)?->name === 'EQ') {
                continue;
            }
            if (count($words) > 2 || (isset($words[1]) && strcasecmp($words[1]->text, 'UNINDEXED') !== 0)) {
                return null;
            }
            $columns[] = TokenDecoder::name($words[0]);
        }
        if ($columns === []) {
            return null;
        }

        return new TableDefinition(
            $columns,
            array_fill_keys($columns, 'TEXT'),
            [],
            [],
            [],
            array_fill_keys($columns, new ColumnDeclaration(ColumnTypeFamily::TEXT, 'TEXT')),
        );
    }

    /**
     * Flattens the left-recursive argument list into its arguments, in order.
     *
     * @return list<Node>
     */
    public function arguments(?Node $list): array
    {
        if ($list === null) {
            return [];
        }
        $arguments = [];
        foreach ($list->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'vtabarglist') {
                $arguments = [...$arguments, ...$this->arguments($child)];
            } elseif ($child->name === 'vtabarg' && $child->span() !== null) {
                $arguments[] = $child;
            }
        }

        return $arguments;
    }
}
