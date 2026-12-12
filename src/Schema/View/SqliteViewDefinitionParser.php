<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Schema\View;

use SqlSemantics\StatementKind;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText;
use ZtdQuery\Schema\ViewDefinition;

/**
 * Reads the query of a view and the relations it depends on.
 */
final class SqliteViewDefinitionParser
{
    private SqliteStatementAnalyzer $analyzer;

    /**
     * Reads statements with the given analyzer, or with a new one.
     */
    public function __construct(?SqliteStatementAnalyzer $analyzer = null)
    {
        $this->analyzer = $analyzer ?? new SqliteStatementAnalyzer();
    }

    /**
     * Returns the definition of a view with the given query.
     *
     * The view depends on each relation its query reads from outside itself, once, in the order the query first
     * names it.
     */
    public function fromQuery(string $query): ViewDefinition
    {
        $statement = $this->analyzer->analyze($query);
        if ($statement === null) {
            return new ViewDefinition($query, []);
        }

        $names = [];
        foreach ($statement->externalTableReferences() as $reference) {
            $names[strtolower($reference->name->name)] ??= $reference->name->name;
        }

        return new ViewDefinition((new StatementText($statement))->withoutTerminator(), array_values($names));
    }

    /**
     * Returns the definition a CREATE VIEW statement declares, or null for any other statement.
     */
    public function fromCreateStatement(string $sql): ?ViewDefinition
    {
        $statement = $this->analyzer->analyze($sql);
        $query = $statement?->kind() === StatementKind::CreateView ? $statement->declarations()[0]->querySpan ?? null : null;

        return $query === null ? null : $this->fromQuery($query->slice($sql));
    }
}
