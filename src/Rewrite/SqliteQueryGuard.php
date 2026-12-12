<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite;

use RuntimeException;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\StatementKind;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\TokenDecoder;
use ZtdQuery\Rewrite\QueryKind;

/**
 * Classifies SQL and enforces ZTD write-protection rules for SQLite.
 * @visibility public
 * @example Identify simulated writes
 *     $guard = new \ZtdQuery\Platform\Sqlite\Rewrite\SqliteQueryGuard();
 *     $guard->classify("DELETE FROM users") // => \ZtdQuery\Rewrite\QueryKind::WRITE_SIMULATED
 */
final class SqliteQueryGuard
{
    private SqliteStatementAnalyzer $analyzer;

    /**
     * Reads statements with the given analyzer, or with a new one.
     * @visibility public
     * @example Classify with the default analyzer
     *     $guard = new \ZtdQuery\Platform\Sqlite\Rewrite\SqliteQueryGuard();
     *     $guard->classify("SELECT 1") // => \ZtdQuery\Rewrite\QueryKind::READ
     */
    public function __construct(?SqliteStatementAnalyzer $analyzer = null)
    {
        $this->analyzer = $analyzer ?? new SqliteStatementAnalyzer();
    }

    /**
     * Classify a SQL string into READ/WRITE_SIMULATED/DDL_SIMULATED or null if unsupported.
     * @visibility public
     * @example Distinguish reads, virtual DDL and unsupported operations
     *     $guard = new \ZtdQuery\Platform\Sqlite\Rewrite\SqliteQueryGuard();
     *     $guard->classify("CREATE TABLE users(id INTEGER)") // => \ZtdQuery\Rewrite\QueryKind::DDL_SIMULATED
     *     $guard->classify("VALUES (1), (2)") // => \ZtdQuery\Rewrite\QueryKind::READ
     *     $guard->classify("VACUUM") // => null
     */
    public function classify(string $sql): ?QueryKind
    {
        $statement = $this->analyzer->analyze($sql);

        return $statement === null ? null : $this->kindOf($statement);
    }

    /**
     * Classifies an analyzed statement, or returns null when ZTD does not simulate it.
     *
     * EXPLAIN and attaching an in-memory database read nothing ZTD shadows, so they are reads.
     * @visibility public
     * @example Classify an analyzed statement
     *     $statement = (new \ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer())->analyze("ATTACH ':memory:' AS aux");
     *     (new \ZtdQuery\Platform\Sqlite\Rewrite\SqliteQueryGuard())->kindOf($statement) // => \ZtdQuery\Rewrite\QueryKind::READ
     */
    public function kindOf(Statement $statement): ?QueryKind
    {
        return match ($statement->kind()) {
            StatementKind::Select, StatementKind::Explain => QueryKind::READ,
            StatementKind::Insert, StatementKind::Replace, StatementKind::Update, StatementKind::Delete => QueryKind::WRITE_SIMULATED,
            StatementKind::CreateTable, StatementKind::DropTable, StatementKind::AlterTable => QueryKind::DDL_SIMULATED,
            StatementKind::Session => $this->attachesMemory($statement) ? QueryKind::READ : null,
            StatementKind::Merge, StatementKind::CreateView, StatementKind::DropView, StatementKind::CreateIndex,
            StatementKind::DropIndex, StatementKind::Ddl, StatementKind::Transaction, StatementKind::Admin,
            StatementKind::ObjectCommand, StatementKind::Script => null,
        };
    }

    /**
     * Answers whether a statement runs as written: EXPLAIN, or attaching an in-memory database.
     * @visibility public
     * @example Recognize statements that pass through unchanged
     *     $statement = (new \ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer())->analyze('EXPLAIN QUERY PLAN SELECT 1');
     *     (new \ZtdQuery\Platform\Sqlite\Rewrite\SqliteQueryGuard())->runsAsWritten($statement) // => true
     */
    public function runsAsWritten(Statement $statement): bool
    {
        return $statement->kind() === StatementKind::Explain || $this->attachesMemory($statement);
    }

    /**
     * Enforce that SQL is allowed under ZTD rules.
     * @visibility public
     * @example Reject statements that cannot be simulated
     *     $guard = new \ZtdQuery\Platform\Sqlite\Rewrite\SqliteQueryGuard();
     *     $guard->assertAllowed('VACUUM') // throws \RuntimeException: Unsupported or unsafe SQL statement
     *
     * @throws RuntimeException When the statement is not simulated.
     */
    public function assertAllowed(string $sql): void
    {
        if ($this->classify($sql) === null) {
            throw new RuntimeException('ZTD Write Protection: Unsupported or unsafe SQL statement.');
        }
    }

    /**
     * Answers whether a statement is `ATTACH [DATABASE] ':memory:' AS name`.
     */
    public function attachesMemory(Statement $statement): bool
    {
        $command = $statement->tree()->find('cmd')[0] ?? null;
        if ($command === null || ($command->tokens()[0] ?? null)?->name !== 'ATTACH') {
            return false;
        }
        foreach ($command->children as $child) {
            if (!$child instanceof Node || $child->name !== 'expr') {
                continue;
            }
            $path = $child->tokens();

            return count($path) === 1 && $path[0]->name === 'STRING' && TokenDecoder::literal($path[0]) === ':memory:';
        }

        return false;
    }
}
