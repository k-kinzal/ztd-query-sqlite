<?php

declare(strict_types=1);

namespace Bench;

use PhpBench\Attributes as Benchmark;
use ZtdQuery\Platform\Sqlite\Rewrite\SqliteRewriter;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Measures fixed rewrite workloads with construction outside the timed subjects.
 */
final class RewriterBench
{
    private SqliteRewriter $rewriter;

    private string $selectSql = 'SELECT id, name, email FROM users WHERE id = 1';

    private string $insertSql = "INSERT INTO users (id, name, email) VALUES (1, 'Alice', 'alice@example.com')";

    /**
     * Recreates dependencies before each benchmark iteration.
     */
    public function setUp(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register(
            'users',
            new TableDefinition(
                ['id', 'name', 'email'],
                ['id' => 'INTEGER', 'name' => 'TEXT', 'email' => 'TEXT'],
                ['id'],
                ['id', 'name'],
                [],
            ),
        );

        $this->rewriter = new SqliteRewriter($store, $registry, new \ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser());
    }

    /**
     * Measures one operation over the fixed SQL fixture.
     */
    #[Benchmark\BeforeMethods('setUp')]
    #[Benchmark\Revs(100)]
    public function benchRewriteSelect(): \ZtdQuery\Rewrite\RewritePlan
    {
        return $this->rewriter->rewrite($this->selectSql);
    }

    /**
     * Measures one operation over the fixed SQL fixture.
     */
    #[Benchmark\BeforeMethods('setUp')]
    #[Benchmark\Revs(100)]
    public function benchRewriteInsert(): \ZtdQuery\Rewrite\RewritePlan
    {
        return $this->rewriter->rewrite($this->insertSql);
    }
}
