<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Shadow;

use SqlSemantics\Platform\Sqlite\Statement;
use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Platform\IdentifierQuoter;
use ZtdQuery\Platform\Sqlite\Rewrite\GeneratedColumn\SqliteGeneratedColumnProjector;
use ZtdQuery\Platform\Sqlite\Rewrite\Transformer\Select\ShadowCteRenderer;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Platform\Sqlite\Sql\Value\SqliteCastRenderer;
use ZtdQuery\Platform\Sqlite\Sql\Value\SqliteValueRenderer;
use ZtdQuery\Platform\ValueRenderer;

/**
 * The shadow CTEs a statement reads: one per shadowed table or view it names, and those the views name in turn.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class ShadowCtes
{
    private IdentifierQuoter $quoter;

    private ShadowCteRenderer $renderer;

    /**
     * Binds the shadowed relations, the analyzer that reads view queries, and the renderers of the shadow rows.
     */
    public function __construct(
        private ShadowRelations $relations,
        private SqliteStatementAnalyzer $analyzer,
        ?CastRenderer $castRenderer = null,
        ?IdentifierQuoter $quoter = null,
        ?ValueRenderer $valueRenderer = null,
    ) {
        $castRenderer ??= new SqliteCastRenderer();
        $this->quoter = $quoter ?? new SqliteIdentifierQuoter();
        $this->renderer = new ShadowCteRenderer(
            $castRenderer,
            new SqliteGeneratedColumnProjector(),
            $this->quoter,
            $valueRenderer ?? new SqliteValueRenderer($castRenderer),
        );
    }

    /**
     * Returns the definitions of the shadow CTEs a statement needs, each as `"name" AS (...)`.
     *
     * Relations the statement declares as CTEs of its own are left to them.
     *
     * @param list<string> $declared Names of the CTEs the statement declares at its top level
     * @return list<string>
     */
    public function for(Statement $statement, array $declared = []): array
    {
        $definitions = array_fill_keys(array_map('strtolower', $declared), null);
        foreach ($this->referencedNames($statement) as $name) {
            $this->resolve($name, $definitions);
        }

        return array_values(array_filter($definitions, static fn (?string $definition): bool => $definition !== null));
    }

    /**
     * Adds the CTE of a relation after the CTEs of the relations it reads; null marks one left out.
     *
     * @param array<string, string|null> $definitions
     */
    public function resolve(string $name, array &$definitions): void
    {
        $key = strtolower($name);
        if (array_key_exists($key, $definitions)) {
            return;
        }
        $definitions[$key] = null;
        $dependencies = [];
        $definition = $this->definition($name, $dependencies);
        foreach ($dependencies as $dependency) {
            $this->resolve($dependency, $definitions);
        }
        unset($definitions[$key]);
        $definitions[$key] = $definition;
    }

    /**
     * Returns the names of the shadowed relations a statement reads, in the order it names them.
     *
     * @return list<string>
     */
    public function referencedNames(Statement $statement): array
    {
        $names = [];
        foreach ((new ShadowEdits($this->relations))->shadowedReferences($statement) as $reference) {
            $names[] = $reference->name->name;
        }

        return $names;
    }

    /**
     * Renders one shadow CTE, queueing the relations a view reads.
     *
     * Returns null for a table the shadow knows no column of.
     *
     * @param list<string> $pending
     */
    public function definition(string $name, array &$pending): ?string
    {
        $held = $this->relations->name($name) ?? $name;
        $relation = $this->relations->get($name);
        if ($relation === null) {
            return null;
        }
        if (isset($relation['viewSql'])) {
            return $this->quoter->quote($held) . ' AS (' . $this->viewBody($relation['viewSql'], $pending) . ')';
        }
        $columns = $relation['columns'];
        $rows = $relation['rows'];
        if ($columns === [] && $rows === []) {
            return null;
        }
        if ($columns === []) {
            $columns = ShadowRelations::rowColumns($rows);
        }

        return $this->renderer->generateCte($held, $rows, $columns, $relation['columnTypes'], $relation['generatedExpressions'] ?? []);
    }

    /**
     * Returns a view's query edited to read the shadow, queueing the relations it reads.
     *
     * @param list<string> $pending
     */
    public function viewBody(string $query, array &$pending): string
    {
        $view = $this->analyzer->analyze($query);
        if ($view === null) {
            return $query;
        }
        array_push($pending, ...$this->referencedNames($view));
        $source = SourceText::of($view);
        $source = $source->withEdits((new ShadowEdits($this->relations))->of($view, $source));
        $body = (new StatementText($view))->body();

        return $body === null ? $query : $source->slice($body);
    }
}
