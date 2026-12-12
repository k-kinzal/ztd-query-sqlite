<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Transformer;

use SqlSemantics\Platform\Sqlite\Statement;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Platform\IdentifierQuoter;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowCtes;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowEdits;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowedStatement;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Platform\Sqlite\Sql\Value\SqliteCastRenderer;
use ZtdQuery\Platform\ValueRenderer;
use ZtdQuery\Rewrite\SqlTransformer;

/**
 * Applies CTE shadowing to SELECT statements for SQLite.
 *
 * The statement is read with the SQLite grammar through SQL Semantics. Each table it reads that the shadow holds
 * becomes a CTE of the shadow rows, joined to the statement's own WITH clause or put in front of it.
 * @visibility public
 * @example Transform a table-free query
 *     $transformer = new \ZtdQuery\Platform\Sqlite\Rewrite\Transformer\SelectTransformer();
 *     $transformer->transform("SELECT 1", []) // => 'SELECT 1'
 *
 * @phpstan-import-type ShadowTables from SqlTransformer
 */
final class SelectTransformer implements SqlTransformer
{
    private CastRenderer $castRenderer;
    private ?IdentifierQuoter $quoter;
    private ?ValueRenderer $valueRenderer;
    private SqliteStatementAnalyzer $analyzer;

    /**
     * Binds the renderers of the shadow rows; each defaults to the SQLite one.
     * @visibility public
     * @example Use the SQLite renderers by default
     *     $transformer = new \ZtdQuery\Platform\Sqlite\Rewrite\Transformer\SelectTransformer();
     *     $transformer->transform("SELECT 1", []) // => 'SELECT 1'
     */
    public function __construct(
        ?CastRenderer $castRenderer = null,
        ?IdentifierQuoter $quoter = null,
        ?ValueRenderer $valueRenderer = null,
        ?SqliteStatementAnalyzer $analyzer = null,
    ) {
        $this->castRenderer = $castRenderer ?? new SqliteCastRenderer();
        $this->quoter = $quoter;
        $this->valueRenderer = $valueRenderer;
        $this->analyzer = $analyzer ?? new SqliteStatementAnalyzer();
    }

    /**
     * {@inheritDoc}
     *
     * @visibility public
     * @example Read fixture rows through SQLite CTE shadowing
     *     $tables = ['users' => ['columns' => ['id', 'name'], 'columnTypes' => [], 'rows' => [['id' => 1, 'name' => 'Alice']]]];
     *     $sql = (new \ZtdQuery\Platform\Sqlite\Rewrite\Transformer\SelectTransformer())->transform('SELECT name FROM users', $tables);
     *     $pdo = new \PDO('sqlite::memory:');
     *     $pdo->query($sql)->fetchColumn() // => 'Alice'
     *
     * @throws UnsupportedSqlException When the text is not one SQLite statement.
     */
    public function transform(string $sql, array $tables): string
    {
        $statement = $this->analyzer->analyze($sql);
        if ($statement === null) {
            throw new UnsupportedSqlException($sql, 'Empty or unparseable');
        }

        return $this->transformStatement($statement, $tables);
    }

    /**
     * Rewrites an analyzed statement to read the shadow of the tables it names.
     * @visibility public
     * @example Shadow an analyzed statement
     *     $statement = (new \ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer())->analyze('SELECT 2');
     *     (new \ZtdQuery\Platform\Sqlite\Rewrite\Transformer\SelectTransformer())->transformStatement($statement, []) // => 'SELECT 2'
     *
     * @phpstan-param ShadowTables $tables
     */
    public function transformStatement(Statement $statement, array $tables): string
    {
        $relations = new ShadowRelations($tables);
        $source = SourceText::of($statement);
        $source = $source->withEdits((new ShadowEdits($relations))->of($statement, $source));
        $shadowed = new ShadowedStatement($statement, $source);

        return $shadowed->read((new ShadowCtes($relations, $this->analyzer, $this->castRenderer, $this->quoter, $this->valueRenderer))->for($statement, $shadowed->declaredNames()));
    }
}
