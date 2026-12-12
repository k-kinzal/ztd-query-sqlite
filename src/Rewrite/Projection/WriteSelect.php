<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Projection;

/**
 * The SELECT a write is simulated by: the rows the write would leave, and the CTEs that SELECT reads.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class WriteSelect
{
    /**
     * @param string $select The SELECT, without a WITH clause
     * @param list<string> $ctes The CTEs it reads besides the shadow and the statement's own, each as `"name" AS (...)`
     */
    public function __construct(
        public readonly string $select,
        public readonly array $ctes = [],
    ) {
    }
}
