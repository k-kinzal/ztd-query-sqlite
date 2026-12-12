<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Mutation\Upsert;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\Span;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\TokenDecoder;
use ZtdQuery\Shadow\Mutation\UpsertColumnSource;
use ZtdQuery\Shadow\Mutation\UpsertExpression;
use ZtdQuery\Shadow\Mutation\UpsertExpressionKind;

/**
 * Reads an expression of an upsert's DO UPDATE side from its syntax tree, for the shadow to evaluate.
 *
 * The shadow evaluates the expression itself when an incoming row conflicts with a row an earlier incoming row
 * already changed, which the database cannot see. Literals, columns of the incoming (`excluded`) and existing
 * rows, arithmetic, comparisons, NOT, AND and OR are supported.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class UpsertExpressions
{
    private const BINARY = [
        'PLUS' => UpsertExpressionKind::Add,
        'MINUS' => UpsertExpressionKind::Subtract,
        'STAR' => UpsertExpressionKind::Multiply,
        'SLASH' => UpsertExpressionKind::Divide,
        'REM' => UpsertExpressionKind::Modulo,
        'EQ' => UpsertExpressionKind::Equal,
        'NE' => UpsertExpressionKind::NotEqual,
        'LT' => UpsertExpressionKind::Less,
        'LE' => UpsertExpressionKind::LessOrEqual,
        'GT' => UpsertExpressionKind::Greater,
        'GE' => UpsertExpressionKind::GreaterOrEqual,
        'AND' => UpsertExpressionKind::And,
        'OR' => UpsertExpressionKind::Or,
    ];

    private const UNARY = [
        'PLUS' => UpsertExpressionKind::UnaryPlus,
        'MINUS' => UpsertExpressionKind::UnaryMinus,
        'NOT' => UpsertExpressionKind::Not,
    ];

    /**
     * Binds the statement and the name of the upsert's target table.
     */
    public function __construct(private Statement $statement, private string $tableName, private string $sql)
    {
    }

    /**
     * Reads the expression at the span, or returns null when it uses anything the shadow cannot evaluate.
     */
    public function at(Span $span): ?UpsertExpression
    {
        foreach ((new StatementTokens($this->statement))->nodes('expr') as $node) {
            if (StatementTokens::span($node)->equals($span)) {
                try {
                    return $this->expression($node);
                } catch (UnsupportedSqlException) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * Reads one expression node.
     *
     * @throws UnsupportedSqlException
     */
    public function expression(Node $node): UpsertExpression
    {
        $children = array_values(array_filter($node->children, static fn (Node|Token $child): bool => $child instanceof Token || $child->span() !== null));

        return $this->leaf($node, $children) ?? $this->composite($children) ?? throw $this->unsupported();
    }

    /**
     * Reads a literal, a bare identifier or a qualified column, or returns null for any other expression.
     *
     * @param list<Node|Token> $children The children of the expression that cover text
     * @throws UnsupportedSqlException
     */
    public function leaf(Node $node, array $children): ?UpsertExpression
    {
        $first = $children[0] ?? null;

        return match (true) {
            count($children) === 1 && $first instanceof Node && $first->name === 'term' => $this->literal($first),
            count($children) === 1 && $first instanceof Token && $first->name === 'ID' => $this->identifier($node, $first),
            count($children) === 3 && $first instanceof Node && $first->name === 'nm' && $children[2] instanceof Node => $this->column($node),
            default => null,
        };
    }

    /**
     * Reads a parenthesized, unary or binary expression, or returns null for any other expression.
     *
     * @param list<Node|Token> $children The children of the expression that cover text
     * @throws UnsupportedSqlException
     */
    public function composite(array $children): ?UpsertExpression
    {
        [$first, $second, $third] = [$children[0] ?? null, $children[1] ?? null, $children[2] ?? null];
        if (count($children) === 2 && $first instanceof Token && isset(self::UNARY[$first->name]) && $second instanceof Node) {
            return UpsertExpression::unary(self::UNARY[$first->name], $this->expression($second));
        }
        if (count($children) !== 3) {
            return null;
        }
        if ($first instanceof Token && $first->name === 'LP' && $second instanceof Node) {
            $inner = $second->name === 'nexprlist' ? ($second->children[0] ?? null) : $second;

            return $inner instanceof Node && $inner->name === 'expr' ? $this->expression($inner) : null;
        }
        if ($first instanceof Node && $second instanceof Token && isset(self::BINARY[$second->name]) && $third instanceof Node) {
            return UpsertExpression::binary(self::BINARY[$second->name], $this->expression($first), $this->expression($third));
        }

        return null;
    }

    /**
     * Reads a literal term.
     *
     * @throws UnsupportedSqlException
     */
    public function literal(Node $term): UpsertExpression
    {
        $tokens = $term->tokens();
        if (count($tokens) !== 1 || !in_array($tokens[0]->name, ['INTEGER', 'FLOAT', 'STRING', 'NULL'], true)) {
            throw $this->unsupported();
        }

        return UpsertExpression::literal(TokenDecoder::literal($tokens[0]));
    }

    /**
     * Reads a bare identifier: a column of the existing row, or TRUE or FALSE where no column has the name.
     */
    public function identifier(Node $node, Token $token): UpsertExpression
    {
        $columns = $this->statement->columnReferencesIn(StatementTokens::span($node));
        if ($columns !== []) {
            return UpsertExpression::column(UpsertColumnSource::Existing, $columns[0]->name);
        }

        return match (strtoupper($token->text)) {
            'TRUE' => UpsertExpression::literal(true),
            'FALSE' => UpsertExpression::literal(false),
            default => UpsertExpression::column(UpsertColumnSource::Existing, TokenDecoder::name($token)),
        };
    }

    /**
     * Reads `excluded.column` or `table.column`.
     *
     * @throws UnsupportedSqlException
     */
    public function column(Node $node): UpsertExpression
    {
        $column = $this->statement->columnReferencesIn(StatementTokens::span($node))[0] ?? null;
        if ($column === null || $column->qualifier === null) {
            throw $this->unsupported();
        }
        if (strcasecmp($column->qualifier, 'excluded') === 0) {
            return UpsertExpression::column(UpsertColumnSource::Incoming, $column->name);
        }
        if (strcasecmp($column->qualifier, $this->tableName) === 0) {
            return UpsertExpression::column(UpsertColumnSource::Existing, $column->name);
        }

        throw $this->unsupported();
    }

    /**
     * Returns the refusal of an expression the shadow cannot evaluate.
     */
    public function unsupported(): UnsupportedSqlException
    {
        return new UnsupportedSqlException($this->sql, 'Unsupported UPSERT expression');
    }
}
