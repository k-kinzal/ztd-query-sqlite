<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite;

use ZtdQuery\Exception\Constraint\CheckViolationException;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\Database\ErrorDialect;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Platform\SchemaParser;
use ZtdQuery\Platform\Sqlite\Rewrite\Error\SqliteErrors;
use ZtdQuery\Platform\Sqlite\Shadow\SqliteMutationResolver;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\CheckExpressions;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Platform\Sqlite\Sql\Value\SqliteCastRenderer;
use ZtdQuery\Rewrite\CheckConstraintDialect;
use ZtdQuery\Rewrite\FirstBrokenCheckSelect;
use ZtdQuery\Rewrite\MultiRewritePlan;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Rewrite\RewriteStateCommitter;
use ZtdQuery\Rewrite\ShadowIdentityAllocator;
use ZtdQuery\Rewrite\SqlRewriter;
use ZtdQuery\Schema\CheckConstraint;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\Row\GeneratedKeys;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Sql\TransactionStatement;

/**
 * SQLite rewrite implementation for ZTD.
 *
 * Reads each statement with the SQLite grammar through SQL Semantics, against the relations the session holds,
 * and rewrites it from that analysis: reads to read shadow CTEs, writes to the SELECT of the rows they leave.
 * @visibility public
 * @example Compose a SQLite rewriter with caller-owned state
 *     $rewriter = new \ZtdQuery\Platform\Sqlite\Rewrite\SqliteRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry(), new \ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser());
 *     $rewriter->rewrite('SELECT 1')->sql() // => 'SELECT 1'
 */
final class SqliteRewriter implements SqlRewriter, RewriteStateCommitter, CheckConstraintDialect, ErrorDialect
{
    /**
     * Returns transaction statement.
     * @visibility public
     * @example Recognize transaction commands independently of query classification
     *     $rewriter = new \ZtdQuery\Platform\Sqlite\Rewrite\SqliteRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry(), new \ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser());
     *     $rewriter->transactionStatement('BEGIN') instanceof \ZtdQuery\Sql\TransactionStatement // => true
     *     $rewriter->transactionStatement('SELECT 1') // => null
     */
    public function transactionStatement(string $sql): ?TransactionStatement
    {
        return (new \ZtdQuery\Platform\Sqlite\Sql\Transaction\SqliteTransactionStatementParser($this->analyzer))->parse($sql);
    }

    private SqliteStatementAnalyzer $analyzer;
    private StatementRewriter $statements;
    private ShadowIdentityAllocator $identities;

    /**
     * Binds the session state the rewrites read and change.
     * @visibility public
     * @example Bind schema and shadow data
     *     $rewriter = new \ZtdQuery\Platform\Sqlite\Rewrite\SqliteRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry(), new \ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser());
     *     $rewriter->rewrite('SELECT 1')->kind() // => \ZtdQuery\Rewrite\QueryKind::READ
     */
    public function __construct(
        ShadowStore $shadowStore,
        TableDefinitionRegistry $registry,
        SchemaParser $schemaParser,
        ?ViewDefinitionSet $views = null,
        ?SqliteStatementAnalyzer $analyzer = null,
        ?CastRenderer $castRenderer = null,
    ) {
        $this->analyzer = $analyzer ?? new SqliteStatementAnalyzer();
        $this->identities = new ShadowIdentityAllocator();
        $this->statements = new StatementRewriter(
            $this->analyzer,
            new SqliteQueryGuard($this->analyzer),
            new SqliteMutationResolver($shadowStore, $registry, $schemaParser, $this->analyzer),
            $registry,
            $shadowStore,
            $views ?? new ViewDefinitionSet(),
            $this->identities,
            $castRenderer ?? new SqliteCastRenderer(),
        );
    }

    /**
     * {@inheritDoc}
     *
     * @throws UnsupportedSqlException When SQL is empty, unparseable, or multi-statement.
     * @throws UnknownSchemaException When SQL references unknown tables/columns.
     * @visibility public
     * @example Reject multiple statements on the single-statement API
     *     $rewriter = new \ZtdQuery\Platform\Sqlite\Rewrite\SqliteRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry(), new \ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser());
     *     $rewriter->rewrite('SELECT 1; SELECT 2') // throws \ZtdQuery\Exception\UnsupportedSqlException: Multi-statement
     */
    public function rewrite(string $sql): RewritePlan
    {
        $statements = $this->analyzer->split($sql);
        if ($statements === []) {
            throw new UnsupportedSqlException($sql, 'Empty or unparseable');
        }

        if (count($statements) === 1) {
            return $this->statements->rewriteStatement($statements[0], $sql);
        }

        throw new UnsupportedSqlException($sql, 'Multi-statement');
    }

    /**
     * {@inheritDoc}
     *
     * @throws UnsupportedSqlException When SQL is empty or unparseable.
     * @throws UnknownSchemaException When SQL references unknown tables/columns.
     * @visibility public
     * @example Produce an ordered multi-statement plan
     *     $rewriter = new \ZtdQuery\Platform\Sqlite\Rewrite\SqliteRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry(), new \ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser());
     *     $plans = $rewriter->rewriteMultiple('SELECT 1; SELECT 2');
     *     $plans->count() // => 2
     *     $plans->get(1)?->sql() // => 'SELECT 2'
     */
    public function rewriteMultiple(string $sql): MultiRewritePlan
    {
        $statements = $this->splitStatements($sql);

        if ($statements === []) {
            throw new UnsupportedSqlException($sql, 'Empty or unparseable');
        }

        $plans = [];
        foreach ($statements as $statement) {
            $plans[] = $this->statements->rewriteStatement($statement, $statement);
        }

        return new MultiRewritePlan($plans);
    }

    /**
     * {@inheritDoc}
     * @visibility public
     * @example Split statements while preserving quoted semicolons
     *     $rewriter = new \ZtdQuery\Platform\Sqlite\Rewrite\SqliteRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry(), new \ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser());
     *     $rewriter->splitStatements("SELECT ';'; SELECT 2") // => ["SELECT ';'", 'SELECT 2']
     */
    public function splitStatements(string $sql): array
    {
        return $this->analyzer->split($sql);
    }

    /**
     * Commits the transformer state after a rewrite completes.
     * @visibility public
     * @example Commit rewrite state after execution
     *     $rewriter = new \ZtdQuery\Platform\Sqlite\Rewrite\SqliteRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry(), new \ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser());
     *     $rewriter->rewrite('SELECT 1');
     *     $rewriter->commitRewriteState();
     *     $rewriter->rewrite('SELECT 2')->sql() // => 'SELECT 2'
     */
    public function commitRewriteState(GeneratedKeys $generated = new GeneratedKeys()): void
    {
        $this->identities->commitProjection($generated);
    }

    /**
     * Returns a SELECT that produces no result rows.
     * @visibility public
     * @example Produce a SELECT with no rows
     *     $rewriter = new \ZtdQuery\Platform\Sqlite\Rewrite\SqliteRewriter(new \ZtdQuery\Shadow\ShadowStore(), new \ZtdQuery\Schema\TableDefinitionRegistry(), new \ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser());
     *     $sql = $rewriter->emptyResultSelect();
     *     $pdo = new \PDO('sqlite::memory:');
     *     $pdo->query($sql)->fetchAll() // => []
     */
    public function emptyResultSelect(): string
    {
        return 'SELECT 1 WHERE 0';
    }
    /**
     * Asks SQLite which CHECK constraint of a table the session's rows break first.
     *
     * SQLite evaluates the constraints in the order the table declares them.
     *
     * {@inheritDoc}
     */
    public function checkQuery(string $tableName, array $checks): string
    {
        return $this->rewrite((new FirstBrokenCheckSelect())->select((new SqliteIdentifierQuoter())->quote($tableName), $checks))->sql();
    }

    /**
     * SQLite does not describe the row it refuses, so there is nothing to ask.
     *
     * {@inheritDoc}
     */
    public function failingRowQuery(string $tableName, array $columns): ?string
    {
        return null;
    }

    /**
     * Refuses a statement as SQLite refuses a row breaking a CHECK constraint.
     *
     * A write is refused with SQLITE_CONSTRAINT and the name of the constraint, or the text of its condition; an
     * ALTER TABLE adding a column whose constraint an existing row breaks is refused with SQLITE_ERROR and no name.
     *
     * {@inheritDoc}
     */
    public function checkViolation(string $sql, string $tableName, CheckConstraint $check, bool $altered, ?array $failingRow = null): SimulationException
    {
        $label = CheckExpressions::label($check);
        if ($altered) {
            return new CheckViolationException($sql, $tableName, $label, 'CHECK constraint failed', 'HY000', 1);
        }

        return new CheckViolationException($sql, $tableName, $label, 'CHECK constraint failed: ' . $label, '23000', 19);
    }
    /**
     * Words a refusal the way SQLite words the same error.
     *
     * {@inheritDoc}
     */
    public function refusal(SimulationException $refusal): ?DatabaseError
    {
        return (new SqliteErrors())->refusal($refusal);
    }

    /**
     * Tells a message ZTD made SQLite fail a rewritten statement with apart from SQLite's own.
     *
     * {@inheritDoc}
     */
    public function raisedRefusal(string $message): ?DatabaseError
    {
        return (new SqliteErrors())->raisedRefusal($message);
    }
}
