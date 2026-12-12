<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Connection\Parameter;

use SqlParser\Lexer\LexicalException;
use SqlParser\Sqlite\SqliteParser;
use ZtdQuery\Platform\ParameterBindingCompiler;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;

/**
 * Compiles PDO parameter values into typed SQLite literals.
 *
 * The parameters are found by the SQLite lexer, and numbered as SQLite numbers them: `?NNN` is parameter NNN, and
 * `?` the one after the largest number before it. A PDO list binds parameter N from index N - 1.
 */
final class SqlitePdoParameterBindingCompiler implements ParameterBindingCompiler
{
    private static ?SqliteParser $lexer = null;

    /**
     * Binds the dependencies used by this operation.
     */
    public function __construct(
        private readonly \ZtdQuery\Platform\Sqlite\Sql\Value\SqliteCastRenderer $castRenderer = new \ZtdQuery\Platform\Sqlite\Sql\Value\SqliteCastRenderer(),
    ) {
    }

    /**
     * Compiles supplied PDO parameters into ordered typed bindings.
     */
    public function compile(string $sql, ?array $params): array
    {
        if ($params === null) {
            return ['sql' => $sql, 'params' => null];
        }
        try {
            $tokens = (self::$lexer ??= new SqliteParser())->tokenize($sql);
        } catch (LexicalException) {
            return ['sql' => $sql, 'params' => $params];
        }

        $replacements = [];
        $numbering = new ParameterNumbering(array_fill_keys(array_keys($params), true));
        foreach ($tokens as $token) {
            if ($token->name !== 'VARIABLE') {
                continue;
            }
            $key = $numbering->key($token->text);
            if ($key === null || !array_key_exists($key, $params)) {
                continue;
            }
            $value = $params[$key];
            $type = match (true) {
                is_bool($value) => new ColumnDeclaration(ColumnTypeFamily::BOOLEAN, 'INTEGER'),
                is_int($value) => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INTEGER'),
                is_float($value) => new ColumnDeclaration(ColumnTypeFamily::DOUBLE, 'REAL'),
                default => null,
            };
            if ($type !== null) {
                $replacements[$token->offset] = [
                    'length' => strlen($token->text),
                    'sql' => $this->castRenderer->renderCast($token->text, $type),
                ];
            }
        }

        return ['sql' => (new ParameterReplacements())->apply($sql, $replacements), 'params' => $params];
    }
}
