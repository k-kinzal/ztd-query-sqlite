<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Shadow;

use SqlSemantics\Binding\WithClause;
use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\Span;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText;

/**
 * Puts shadow CTEs in front of a statement, or of the SELECT a write is simulated by.
 *
 * The CTEs join the statement's own top-level WITH clause when it has one, before its first CTE, so that a CTE
 * of the statement shadows a table of the same name as it did before. A statement without one gets a WITH clause.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class ShadowedStatement
{
    private ?WithClause $with;

    private Span $body;

    /**
     * Binds the statement and its source, edited to read the shadow.
     */
    public function __construct(Statement $statement, private SourceText $source)
    {
        $this->with = self::topLevelWith($statement);
        $this->body = (new StatementText($statement))->body() ?? $statement->span();
    }

    /**
     * Returns the names of the CTEs the statement declares at its top level.
     *
     * @return list<string>
     */
    public function declaredNames(): array
    {
        return $this->with === null ? [] : array_map(static fn ($cte): string => $cte->name, $this->with->ctes);
    }

    /**
     * Returns the statement reading the given shadow CTEs.
     *
     * @param list<string> $ctes
     */
    public function read(array $ctes): string
    {
        $first = $this->with?->ctes[0] ?? null;
        if ($ctes === []) {
            return $this->source->slice($this->body);
        }
        if ($first === null) {
            return 'WITH ' . implode(",\n", $ctes) . "\n" . $this->source->slice($this->body);
        }

        return $this->source->slice(new Span($this->body->start, $first->span->start))
            . implode(",\n", $ctes) . ",\n"
            . $this->source->slice(new Span($first->span->start, $this->body->end));
    }

    /**
     * Returns a SELECT reading the shadow CTEs, the statement's own CTEs, and the CTEs the SELECT adds.
     *
     * @param list<string> $shadow
     * @param list<string> $added
     */
    public function select(array $shadow, array $added, string $select): string
    {
        $ctes = [...$shadow, ...$this->ownCtes(), ...$added];
        if ($ctes === []) {
            return $select;
        }

        return 'WITH ' . ($this->with?->recursive === true ? 'RECURSIVE ' : '') . implode(",\n", $ctes) . "\n" . $select;
    }

    /**
     * Returns the text of the CTEs the statement declares at its top level.
     *
     * @return list<string>
     */
    public function ownCtes(): array
    {
        $ctes = $this->with->ctes ?? [];

        return array_map(fn ($cte): string => $this->source->slice($cte->span), $ctes);
    }

    /**
     * Returns the WITH clause of the statement's top-level scope, if it has one.
     */
    public static function topLevelWith(Statement $statement): ?WithClause
    {
        $root = null;
        foreach ($statement->scopes() as $scope) {
            if ($scope->parentId === null) {
                $root = $scope->id;
                break;
            }
        }
        foreach ($statement->withClauses() as $with) {
            if ($with->scopeId === $root && $with->ctes !== []) {
                return $with;
            }
        }

        return null;
    }
}
