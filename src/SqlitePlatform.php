<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite;

use ZtdQuery\Connection\ConnectionInterface;
use ZtdQuery\Platform;
use ZtdQuery\Platform\CopySupport;
use ZtdQuery\Platform\ForeignKeySetting;
use ZtdQuery\Platform\ParameterBindingCompiler;
use ZtdQuery\Platform\ResultColumnTypeResolver;
use ZtdQuery\Rewrite\SqlRewriter;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Database semantics for SQLite.
 *
 * Inject this platform into a QueryExecutor or a driver adapter. Each executor owns
 * its session state and receives an independent rewrite pipeline. Foreign keys are checked while the connection's
 * `foreign_keys` setting is on, which SQLite leaves off unless the application turns it on.
 * @visibility public
 * @example Inject database semantics without creating a session
 *     $platform = new \ZtdQuery\Platform\Sqlite\SqlitePlatform();
 *     $platform instanceof \ZtdQuery\Platform // => true
 */
final class SqlitePlatform implements Platform, ForeignKeySetting
{
    /**
     * {@inheritDoc}
     */
    public function reflectSchema(ConnectionInterface $connection): TableDefinitionRegistry
    {
        $schemaParser = new Schema\SqliteSchemaParser();
        $registry = new TableDefinitionRegistry();

        $reflector = new Schema\SqliteSchemaReflector($connection);
        foreach ($reflector->reflectAll() as $tableName => $createSql) {
            $definition = $schemaParser->parse($createSql);
            if ($definition !== null) {
                $registry->register($tableName, $definition);
            }
        }

        return $registry;
    }

    /**
     * {@inheritDoc}
     */
    public function reflectViews(ConnectionInterface $connection): ViewDefinitionSet
    {
        $reflector = new Schema\SqliteSchemaReflector($connection);
        $views = new ViewDefinitionSet();
        foreach ($reflector->reflectViews() as $viewName => $definition) {
            $views->register($viewName, $definition);
        }

        return $views;
    }

    /**
     * {@inheritDoc}
     */
    public function createRewriter(ShadowStore $store, TableDefinitionRegistry $registry, ViewDefinitionSet $views): SqlRewriter
    {
        return new Rewrite\SqliteRewriter($store, $registry, new Schema\SqliteSchemaParser(), $views);
    }

    /**
     * {@inheritDoc}
     */
    public function copySupport(): ?CopySupport
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function parameterBindingCompiler(): ParameterBindingCompiler
    {
        return new Connection\Parameter\SqlitePdoParameterBindingCompiler();
    }

    /**
     * {@inheritDoc}
     */
    public function resultColumnTypeResolver(): ResultColumnTypeResolver
    {
        return new Connection\Result\SqlitePdoResultColumnTypeResolver();
    }

    /**
     * {@inheritDoc}
     *
     * SQLite reads `PRAGMA foreign_keys` per connection. It ignores a change to it inside a transaction, so what the
     * pragma answers is what the next statement is checked under.
     */
    public function enforcesForeignKeys(ConnectionInterface $connection): bool
    {
        $statement = $connection->query('PRAGMA foreign_keys');
        $row = $statement === false ? [] : ($statement->fetchAll()[0] ?? []);

        $setting = $row['foreign_keys'] ?? 0;

        return is_numeric($setting) && (int) $setting === 1;
    }
}
