<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Analysis;

use SqlSemantics\AnalysisContext;
use SqlSemantics\Schema\TableDeclaration;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\TableDeclarations;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

/**
 * The analysis context of the relations a ZTD session holds.
 *
 * When the session knows any relation, the context is complete: a table or column the session does not hold
 * is reported as a name that resolves to nothing. A session that knows no relation yet
 * gives an open context, in which every name is taken to exist.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class SessionCatalog
{
    /**
     * Binds the session state the context describes.
     */
    public function __construct(
        private SqliteStatementAnalyzer $analyzer,
        private TableDefinitionRegistry $registry,
        private ShadowStore $shadowStore,
        private ViewDefinitionSet $views,
    ) {
    }

    /**
     * Answers whether the session knows any relation.
     */
    public function knowsRelations(): bool
    {
        return $this->shadowStore->getAll() !== [] || $this->registry->hasAnyTables() || $this->views->hasAnyViews();
    }

    /**
     * Returns the context of the relations the session holds, or null when it knows none.
     */
    public function context(): ?AnalysisContext
    {
        if (!$this->knowsRelations()) {
            return null;
        }
        $declarations = new TableDeclarations();
        $tables = [];
        foreach ([...$this->registry->getAll(), ...$this->registry->getAllRemoved()] as $name => $definition) {
            $tables[strtolower($name)] ??= $declarations->fromDefinition($name, $definition);
        }
        foreach ($this->shadowStore->getAll() as $name => $rows) {
            $tables[strtolower($name)] ??= $declarations->fromColumns($name, \ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations::rowColumns($rows));
        }
        $semantics = $this->analyzer->semantics();
        $context = $semantics->context(array_values($tables));
        foreach ($this->views->orderedDefinitions() as $name => $definition) {
            if (isset($tables[strtolower($name)])) {
                continue;
            }
            $tables[strtolower($name)] = $this->view($declarations, $name, $definition->query, $context);
            $context = $semantics->context(array_values($tables));
        }

        return $context;
    }

    /**
     * Declares a view from the result of its query against the relations declared before it.
     */
    public function view(TableDeclarations $declarations, string $name, string $query, AnalysisContext $context): TableDeclaration
    {
        $shape = $this->analyzer->analyze($query, $context)?->shape();

        return $declarations->fromViewFields($name, $shape->fields ?? [], $shape->complete ?? false);
    }
}
