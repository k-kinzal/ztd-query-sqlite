<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Shadow;

use ZtdQuery\Rewrite\SqlTransformer;

/**
 * The relations a statement can read from the shadow, looked up by name as SQLite compares names.
 *
 * @phpstan-import-type ShadowTable from SqlTransformer
 * @phpstan-import-type ShadowTables from SqlTransformer
 */
final class ShadowRelations
{
    /**
     * @var array<string, string> Lowercased name => name as the session holds it
     */
    private array $names = [];

    /**
     * @phpstan-param ShadowTables $tables Name => what the shadow holds for it
     */
    public function __construct(public readonly array $tables)
    {
        foreach (array_keys($tables) as $name) {
            $this->names[strtolower($name)] ??= $name;
        }
    }

    /**
     * Answers whether the shadow holds a relation of the name.
     */
    public function has(string $name): bool
    {
        return isset($this->names[strtolower($name)]);
    }

    /**
     * Returns the name the session holds the relation under, or null when it holds none.
     */
    public function name(string $name): ?string
    {
        return $this->names[strtolower($name)] ?? null;
    }

    /**
     * Returns what the shadow holds for a relation, or null when it holds none.
     *
     * @phpstan-return ShadowTable|null
     */
    public function get(string $name): ?array
    {
        $held = $this->name($name);

        return $held === null ? null : $this->tables[$held];
    }

    /**
     * Returns the columns of a shadowed table, or null for a view or a relation the shadow does not hold.
     *
     * @return list<string>|null
     */
    public function columns(string $name): ?array
    {
        $table = $this->get($name);
        if ($table === null || isset($table['viewSql'])) {
            return null;
        }

        return array_values($table['columns']);
    }

    /**
     * Collects the column names shadow rows hold, in the order they first appear.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return list<string>
     */
    public static function rowColumns(array $rows): array
    {
        $columns = [];
        foreach ($rows as $row) {
            foreach (array_keys($row) as $column) {
                $columns[$column] = true;
            }
        }

        return array_map('strval', array_keys($columns));
    }
}
