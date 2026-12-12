<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Schema;

use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\RelationKind;
use SqlSemantics\StatementKind;
use ZtdQuery\Platform\SchemaParser;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Schema\TableDefinition;

/**
 * SQLite implementation of SchemaParser.
 *
 * Reads CREATE TABLE statements with the SQLite grammar, through SQL Semantics.
 * @visibility public
 * @example Inspect a CREATE TABLE definition
 *     $schema = (new \ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser())->parse('CREATE TABLE users(id INTEGER PRIMARY KEY)');
 *     $schema?->primaryKeys // => ['id']
 */
final class SqliteSchemaParser implements SchemaParser
{
    private SqliteStatementAnalyzer $analyzer;

    /**
     * Reads statements with the given analyzer, or with a new one.
     *
     * @visibility public
     * @example Share the analyzer the rewriter reads statements with
     *     $parser = new \ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser();
     *     $parser->parse('CREATE TABLE t (a TEXT)')?->columns // => ['a']
     */
    public function __construct(?SqliteStatementAnalyzer $analyzer = null)
    {
        $this->analyzer = $analyzer ?? new SqliteStatementAnalyzer();
    }

    /**
     * {@inheritDoc}
     *
     * @visibility public
     * @example Reflect declared columns and primary keys from SQLite DDL
     *     $schema = (new \ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser())->parse('CREATE TABLE users(id INTEGER PRIMARY KEY, name TEXT)');
     *     $schema?->columns // => ['id', 'name']
     *     $schema?->primaryKeys // => ['id']
     */
    public function parse(string $createTableSql): ?TableDefinition
    {
        $statement = $this->analyzer->analyze($createTableSql);

        return $statement === null ? null : $this->fromStatement($statement);
    }

    /**
     * Returns the definition a CREATE TABLE statement declares, or null for any other statement and for one
     * whose analysis reports an error.
     *
     * @visibility public
     * @example Read the definition of an analyzed statement
     *     $statement = (new \ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer())->analyze('CREATE TABLE t (a TEXT NOT NULL)');
     *     (new \ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser())->fromStatement($statement)?->notNullColumns // => ['a']
     */
    public function fromStatement(Statement $statement): ?TableDefinition
    {
        if ($statement->kind() !== StatementKind::CreateTable || $statement->hasErrors()) {
            return null;
        }
        $declaration = $statement->declarations()[0] ?? null;
        if ($declaration === null) {
            return null;
        }
        if ($declaration->kind === RelationKind::VirtualTable) {
            return (new Create\Fts5Table())->definition($statement);
        }

        return (new Create\DeclaredTable())->definition($declaration, $statement);
    }
}
