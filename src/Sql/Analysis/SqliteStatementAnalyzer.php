<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Sql\Analysis;

use SqlSemantics\AnalysisContext;
use SqlSemantics\AnalysisException;
use SqlSemantics\Platform\Sqlite\Semantics;
use SqlSemantics\Platform\Sqlite\Statement;

/**
 * Reads SQLite statements with the SQLite grammar through SQL Semantics.
 *
 * Every decision ZTD takes about a statement (its kind, the tables it reads, its clauses and their spans)
 * comes from the analysis this class returns, never from scanning the SQL text.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class SqliteStatementAnalyzer
{
    private static ?Semantics $shared = null;

    private Semantics $semantics;

    /**
     * Uses the given semantics, or one shared by every analyzer of the process.
     */
    public function __construct(?Semantics $semantics = null)
    {
        $this->semantics = $semantics ?? (self::$shared ??= new Semantics());
    }

    /**
     * Returns the semantics the statements are read with.
     */
    public function semantics(): Semantics
    {
        return $this->semantics;
    }

    /**
     * Reads one statement against the given context, keeping its diagnostics instead of throwing.
     *
     * Returns null when the text is not one statement of the SQLite grammar: when it holds no statement, more
     * than one, or text the grammar rejects.
     */
    public function analyze(string $sql, ?AnalysisContext $context = null): ?Statement
    {
        try {
            $statement = $this->semantics->inspect($sql, $context);
        } catch (AnalysisException) {
            return null;
        }

        if ((new StatementText($statement))->body() === null || count((new StatementTokens($statement))->nodes('cmd')) > 1) {
            return null;
        }

        return $statement;
    }

    /**
     * Returns why the analysis of a text stopped, or null when it did not stop.
     *
     * The reason is SQL Semantics' own: a syntax error, or something in the statement it cannot bind. ZTD passes it
     * on without reading it.
     */
    public function failure(string $sql, ?AnalysisContext $context = null): ?AnalysisException
    {
        try {
            $this->semantics->inspect($sql, $context);
        } catch (AnalysisException $exception) {
            return $exception;
        }

        return null;
    }

    /**
     * Splits a script into its statements, each without the semicolon that ends it.
     *
     * Empty statements are dropped. A script the grammar cannot split is returned whole, so that reading it
     * reports the syntax error.
     *
     * @return list<string>
     */
    public function split(string $sql): array
    {
        try {
            $pieces = $this->semantics->split($sql);
        } catch (AnalysisException) {
            return [$sql];
        }
        $statements = [];
        foreach ($pieces as $piece) {
            $statement = $this->analyze($piece);
            if ($statement === null) {
                if ($this->hasTokens($piece)) {
                    $statements[] = $piece;
                }
                continue;
            }
            $statements[] = (new StatementText($statement))->withoutTerminator();
        }

        return $statements;
    }

    /**
     * Answers whether a piece of a script holds anything but comments, whitespace and terminators.
     */
    public function hasTokens(string $piece): bool
    {
        try {
            return (new StatementText($this->semantics->inspect($piece)))->body() !== null;
        } catch (AnalysisException) {
            return true;
        }
    }
}
