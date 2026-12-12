<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\GeneratedColumn;

use ZtdQuery\Platform\IdentifierQuoter;
use ZtdQuery\Platform\Sqlite\Sql\Value\Affinity;
use ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage;
use ZtdQuery\Schema\ColumnDeclaration;

/**
 * Recomputes database-generated columns from a complete base-row projection.
 *
 * A generated value is converted by its column's affinity, as a stored value is
 * (https://www.sqlite.org/gencol.html).
 */
final class SqliteGeneratedColumnProjector
{
    private const SOURCE_ALIAS = '__ztd_generated_source';

    private readonly IdentifierQuoter $quoter;

    /**
     * Binds the dependencies used by this operation.
     */
    public function __construct()
    {
        $this->quoter = new \ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter();
    }

    /**
     * @param array<int, string> $columns
     * @param array<string, string> $generatedExpressions
     * @param array<string, ColumnDeclaration> $columnTypes
     */
    public function project(string $sourceSql, array $columns, array $generatedExpressions, array $columnTypes = []): string
    {
        if ($generatedExpressions === []) {
            return $sourceSql;
        }

        $sourceAlias = $this->quoter->quote(self::SOURCE_ALIAS);
        $selects = [];
        foreach ($columns as $column) {
            $quotedColumn = $this->quoter->quote($column);
            $expression = $generatedExpressions[$column] ?? null;
            $affinity = Affinity::of($columnTypes[$column] ?? null);
            $selects[] = match (true) {
                $expression === null => "$sourceAlias.$quotedColumn AS $quotedColumn",
                $affinity === Affinity::Blob => "$expression AS $quotedColumn",
                default => (new ColumnStorage())->converted("+$expression", $affinity) . " AS $quotedColumn",
            };
        }

        return 'SELECT ' . implode(', ', $selects) . " FROM ($sourceSql) AS $sourceAlias";
    }
}
