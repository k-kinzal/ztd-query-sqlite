<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Projection;

use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Platform\Sqlite\Statement;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;
use ZtdQuery\Rewrite\ReturningProjection;

/**
 * The RETURNING clause of a write, as the projection of the written rows it asks for.
 *
 * ZTD answers RETURNING from the rows the write leaves, so each item has to be a column of the written table:
 * a bare or qualified column, with or without an alias, or a wildcard.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class ReturningItems
{
    /**
     * Binds the statement the clause belongs to.
     */
    public function __construct(private Statement $statement)
    {
    }

    /**
     * Returns the projection the RETURNING shape asks for, or null when the write has no RETURNING clause.
     *
     * @throws UnsupportedSqlException When an item is not a column of the written table.
     */
    public function of(?RowShape $shape, string $sql): ?ReturningProjection
    {
        if ($shape === null) {
            return null;
        }
        $tokens = new StatementTokens($this->statement);
        $items = [];
        $lastStar = null;
        foreach ($shape->fields as $field) {
            if ($field->fromStar) {
                $key = $field->span->start . ':' . $field->span->end;
                if ($key !== $lastStar) {
                    $items[] = ['source' => null, 'output' => null];
                }
                $lastStar = $key;
                continue;
            }
            $lastStar = null;
            $source = $this->sourceColumn($field, $tokens);
            if ($source === null || $field->name === null) {
                throw new UnsupportedSqlException($sql, 'RETURNING supports columns, qualified columns, aliases, and wildcard projections');
            }
            $items[] = ['source' => $source, 'output' => $field->name];
        }
        if ($items === []) {
            throw new UnsupportedSqlException($sql, 'RETURNING requires a projection');
        }

        return ReturningProjection::fromItems($items);
    }

    /**
     * Returns the column an item reads when the item is that column, optionally aliased, and null otherwise.
     */
    public function sourceColumn(Field $field, StatementTokens $tokens): ?string
    {
        if ($field->sourceColumn === null) {
            return null;
        }
        $columns = $this->statement->columnReferencesIn($field->span);
        if (count($columns) !== 1 || $columns[0]->span->start !== $field->span->start) {
            return null;
        }
        $rest = array_values(array_filter(
            $tokens->within($field->span),
            static fn ($token): bool => $token->offset >= $columns[0]->span->end,
        ));
        $aliased = match (count($rest)) {
            0 => true,
            1 => true,
            2 => $rest[0]->name === 'AS',
            default => false,
        };

        return $aliased ? $field->sourceColumn->name : null;
    }
}
