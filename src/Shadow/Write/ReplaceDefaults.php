<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Write;

use ZtdQuery\Schema\TableDefinition;

/**
 * The columns SQLite writes the default of in place of a NULL: under the REPLACE conflict resolution, a NULL in a
 * NOT NULL column that has a default (https://www.sqlite.org/lang_conflict.html).
 *
 * `REPLACE` and `INSERT OR REPLACE` resolve a NOT NULL violation this way; a NOT NULL column without a default is
 * still refused. The statement reads the value again to find the rows it collides with, so the default is written by
 * the result select.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 *
 * @example
 *     (new \ZtdQuery\Platform\Sqlite\Shadow\Write\ReplaceDefaults())->columns(new \ZtdQuery\Schema\TableDefinition(['id', 'n', 'd'], [], ['id'], ['n', 'd'], [], columnDefaults: ['d' => '7']), true) // => ['d']
 */
final class ReplaceDefaults
{
    /**
     * Returns the NOT NULL columns with a default that the write fills in place of a NULL, none unless it replaces.
     *
     * @return list<string>
     *
     * @example
     *     (new \ZtdQuery\Platform\Sqlite\Shadow\Write\ReplaceDefaults())->columns(new \ZtdQuery\Schema\TableDefinition(['id', 'd'], [], ['id'], ['d'], [], columnDefaults: ['d' => '7']), false) // => []
     */
    public function columns(?TableDefinition $definition, bool $replaces): array
    {
        if (!$replaces || $definition === null) {
            return [];
        }

        return array_values(array_filter(
            $definition->notNullColumns,
            static fn (string $column): bool => array_key_exists($column, $definition->columnDefaults),
        ));
    }
}
