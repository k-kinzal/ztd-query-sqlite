<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Sql\Analysis;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\Span;

/**
 * The tokens and syntax nodes the grammar produced for an analyzed statement.
 *
 * Used where SQL Semantics reports where a construct is but not how it is spelled, such as whether a column
 * reference names a schema, or which index hint follows a table.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class StatementTokens
{
    /**
     * @var list<Token>
     */
    private array $tokens;

    /**
     * Reads the tokens of the statement's syntax tree, in source order, leaving out empty ones.
     */
    public function __construct(private Statement $statement)
    {
        $this->tokens = array_values(array_filter(
            $statement->tree()->tokens(),
            static fn (Token $token): bool => $token->text !== '',
        ));
    }

    /**
     * Returns the tokens that lie inside the span, in source order.
     *
     * @return list<Token>
     */
    public function within(Span $span): array
    {
        return array_values(array_filter(
            $this->tokens,
            static fn (Token $token): bool => $span->start <= $token->offset && $token->end() <= $span->end,
        ));
    }

    /**
     * Widens a span over the parentheses written right around it, or returns it unchanged.
     */
    public function parenthesized(Span $span): Span
    {
        $before = null;
        $after = null;
        foreach ($this->tokens as $token) {
            if ($token->end() <= $span->start) {
                $before = $token;
            } elseif ($after === null && $token->offset >= $span->end) {
                $after = $token;
            }
        }
        if ($before?->name !== 'LP' || $after?->name !== 'RP') {
            return $span;
        }

        return new Span($before->offset, $after->end());
    }

    /**
     * Returns the syntax nodes of the given grammar symbol that cover any text, in source order.
     *
     * @return list<Node>
     */
    public function nodes(string $name): array
    {
        return array_values(array_filter(
            $this->statement->tree()->find($name),
            static fn (Node $node): bool => $node->span() !== null,
        ));
    }

    /**
     * Returns the span a syntax node covers.
     */
    public static function span(Node|Token $element): Span
    {
        if ($element instanceof Token) {
            return new Span($element->offset, $element->end());
        }
        $span = $element->span() ?? [0, 0];

        return new Span($span[0], $span[1]);
    }
}
