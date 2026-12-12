<?php

declare(strict_types=1);

namespace Bench;

use PhpBench\Attributes as Benchmark;
use SqlSemantics\Platform\Sqlite\Statement;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;

/**
 * Measures fixed analysis workloads with construction outside the timed subjects.
 */
final class ParserBench
{
    private SqliteStatementAnalyzer $analyzer;

    private string $selectSql = 'SELECT u.id, u.name, o.status FROM users u JOIN orders o ON o.user_id = u.id WHERE u.id = 1';

    private string $insertSql = "INSERT INTO users (id, name, email) VALUES (1, 'Alice', 'alice@example.com')";

    /**
     * Recreates dependencies before each benchmark iteration.
     */
    public function setUp(): void
    {
        $this->analyzer = new SqliteStatementAnalyzer();
    }

    /**
     * Measures one operation over the fixed SQL fixture.
     */
    #[Benchmark\BeforeMethods('setUp')]
    #[Benchmark\Revs(250)]
    public function benchAnalyzeSelect(): ?Statement
    {
        return $this->analyzer->analyze($this->selectSql);
    }

    /**
     * Measures one operation over the fixed SQL fixture.
     *
     * @return list<string>
     */
    #[Benchmark\BeforeMethods('setUp')]
    #[Benchmark\Revs(250)]
    public function benchSplitInsert(): array
    {
        return $this->analyzer->split($this->insertSql);
    }
}
