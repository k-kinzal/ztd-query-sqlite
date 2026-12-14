<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Sql\Analysis;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\Schema\TableDeclaration;
use ZtdQuery\Schema\CheckConstraint;

/**
 * Reads the CHECK constraints of a SQLite table as SQLite reads them.
 *
 * SQLite evaluates the constraints in the order the table declares them, and names a constraint that has no name
 * after the text of its condition: the text between the parentheses with the white space around it removed, and
 * dequoted when it begins with a quote, so `CHECK ("b" < 100)` is reported as `b`. Renaming a column rewrites the
 * conditions that name it, and dropping a column a condition names is refused.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class CheckExpressions
{
    private SqliteStatementAnalyzer $analyzer;

    /**
     * Binds the analyzer that reads a condition.
     */
    public function __construct(?SqliteStatementAnalyzer $analyzer = null)
    {
        $this->analyzer = $analyzer ?? new SqliteStatementAnalyzer();
    }

    /**
     * Returns the constraints a table declares, in the order SQLite evaluates them, named as SQLite names them.
     *
     * @return list<CheckConstraint>
     */
    public function of(TableDeclaration $declaration, ?Statement $statement = null): array
    {
        $names = $statement === null ? [] : $this->names($statement->tree());
        $named = count($names) === count($declaration->checkConstraints);
        $checks = [];
        foreach ($declaration->checkConstraints as $index => $check) {
            $checks[] = new CheckConstraint($named ? $names[$index] : $check->name, $check->expression);
        }

        return $checks;
    }

    /**
     * Returns the name SQLite gives each CHECK of a CREATE TABLE, in order: the last `CONSTRAINT <name>` before it.
     *
     * SQLite forgets that name only where a column definition begins and at a comma between two table
     * constraints, so a name stays with every constraint after it until then: in `a INT CONSTRAINT x CHECK (a > 0)
     * CHECK (a < 9)` both checks are named `x`, and so is a table CHECK that follows the last column.
     *
     * @return list<string|null>
     */
    public function names(Node $tree): array
    {
        $names = [];
        $current = null;
        $pending = [$tree];
        while ($pending !== []) {
            $node = array_shift($pending);
            if (!$node instanceof Node) {
                continue;
            }
            $first = $node->firstToken();
            if ($node->name === 'columnname' || ($node->name === 'tconscomma' && $first !== null)) {
                $current = null;
            } elseif (in_array($node->name, ['ccons', 'tcons'], true) && $first?->name === 'CONSTRAINT') {
                $nm = $node->find('nm')[0] ?? null;
                $current = $nm === null ? null : self::dequoted(trim($nm->toString(), " \n\r\t\v\x00"));
            } elseif (in_array($node->name, ['ccons', 'tcons'], true) && $first?->name === 'CHECK') {
                $names[] = $current;
            }
            array_unshift($pending, ...$node->children);
        }

        return $names;
    }

    /**
     * Returns what SQLite reports a constraint by: its name, or the dequoted text of its condition.
     */
    public static function label(CheckConstraint $check): string
    {
        return $check->name ?? self::dequoted($check->expression);
    }

    /**
     * Dequotes a text that begins with a quote, as SQLite dequotes a name: up to the quote that closes it.
     */
    public static function dequoted(string $text): string
    {
        $quote = $text[0] ?? '';
        if (!in_array($quote, ['"', "'", '`', '['], true)) {
            return $text;
        }
        $close = $quote === '[' ? ']' : $quote;
        $dequoted = '';
        $length = strlen($text);
        for ($i = 1; $i < $length; $i++) {
            if ($text[$i] === $close && ($text[$i + 1] ?? '') === $close) {
                $dequoted .= $close;
                $i++;
            } elseif ($text[$i] === $close) {
                break;
            } else {
                $dequoted .= $text[$i];
            }
        }

        return $dequoted;
    }

    /**
     * Answers whether a condition names a column.
     */
    public function references(string $expression, string $column): bool
    {
        return $this->columnTokens($expression, $column) !== [];
    }

    /**
     * Returns a condition with a column renamed, as SQLite rewrites it: a quoted name stays quoted, and a bare name
     * stays bare unless the new name cannot be written bare.
     */
    public function renamed(string $expression, string $old, string $new): string
    {
        $bare = preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $new) === 1 ? $new : self::quoted($new);
        foreach (array_reverse($this->columnTokens($expression, $old)) as $token) {
            $replacement = in_array($token->text[0] ?? '', ['"', '`', '['], true) ? self::quoted($new) : $bare;
            $expression = substr_replace($expression, $replacement, $token->offset, strlen($token->text));
        }

        return $expression;
    }

    /**
     * Quotes a name with double quotes.
     */
    public static function quoted(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /**
     * Returns the tokens of a condition that name a column, with offsets into the condition.
     *
     * @return list<Token>
     */
    public function columnTokens(string $expression, string $column): array
    {
        $prefix = 'SELECT ';
        $statement = $this->analyzer->analyze($prefix . $expression);
        $tokens = $statement === null ? [] : $statement->tree()->tokens();
        $named = [];
        foreach ($tokens as $index => $token) {
            $next = $tokens[$index + 1] ?? null;
            $word = $token->name === 'ID' || preg_match('/^[A-Za-z_][A-Za-z0-9_$]*$/', $token->text) === 1;
            if ($word && $token->offset >= strlen($prefix) && $next?->name !== 'LP' && strcasecmp(self::dequoted($token->text), $column) === 0) {
                $named[] = new Token($token->symbol, $token->name, $token->text, $token->offset - strlen($prefix), $token->leading);
            }
        }

        return $named;
    }
}
