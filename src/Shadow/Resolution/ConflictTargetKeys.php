<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Resolution;

/**
 * Picks the keys an upsert's conflict target names.
 *
 * `ON CONFLICT (columns)` applies to the one uniqueness constraint over exactly those columns: a row that collides
 * on any other key is an error, not a conflict the upsert resolves. Without a target, every key counts.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class ConflictTargetKeys
{
    /**
     * Returns the keys a conflict is looked for on.
     *
     * A target that matches none of the declared keys, as one naming a unique index ZTD does not know of, is taken
     * as the key itself.
     *
     * @param array<string, array<int, string>> $declared Keys the table declares, by name
     * @param list<string> $target Columns the conflict target names, or none
     * @return array<string, array<int, string>>
     */
    public function of(array $declared, array $target): array
    {
        if ($target === []) {
            return $declared;
        }
        $wanted = self::normalized($target);
        $matches = array_filter($declared, static fn (array $columns): bool => self::normalized($columns) === $wanted);

        return $matches !== [] ? $matches : ['conflict_target' => $target];
    }

    /**
     * Returns the columns of a key in a form that compares as SQLite compares names: in any order and any case.
     *
     * @param array<int, string> $columns
     * @return list<string>
     */
    public static function normalized(array $columns): array
    {
        $names = array_map('strtolower', array_values($columns));
        sort($names);

        return $names;
    }
}
