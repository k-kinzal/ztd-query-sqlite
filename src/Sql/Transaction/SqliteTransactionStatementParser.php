<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Sql\Transaction;

use SqlSemantics\StatementKind;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Sql\TransactionStatement;
use ZtdQuery\Sql\TransactionStatementParser;

/**
 * Parses SQLite transactions and savepoints into portable operations.
 */
final class SqliteTransactionStatementParser implements TransactionStatementParser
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
     * Parses the supplied SQL into its supported structured representation.
     */
    public function parse(string $sql): ?TransactionStatement
    {
        $statement = $this->analyzer->analyze($sql);
        if ($statement === null || $statement->kind() !== StatementKind::Transaction) {
            return null;
        }
        $command = $statement->tree()->find('cmd')[0] ?? null;
        if ($command === null) {
            return null;
        }
        [$keyword, $name] = TransactionCommand::read($command);

        return match ($keyword) {
            'BEGIN' => TransactionStatement::begin(),
            'COMMIT', 'END' => TransactionStatement::commit(),
            'ROLLBACK' => $name === null ? TransactionStatement::rollback() : TransactionStatement::rollbackTo($name),
            'SAVEPOINT' => $name === null ? null : TransactionStatement::savepoint($name),
            'RELEASE' => $name === null ? null : TransactionStatement::release($name),
            default => null,
        };
    }
}
