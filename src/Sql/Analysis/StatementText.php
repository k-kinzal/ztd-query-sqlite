<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Sql\Analysis;

use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\Span;

/**
 * The text of an analyzed statement between its first token and the token before its terminating semicolon.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class StatementText
{
    /**
     * Binds the statement whose text is read.
     */
    public function __construct(private Statement $statement)
    {
    }

    /**
     * Returns the span from the first token to the last token that is not a statement terminator.
     *
     * Leading comments and whitespace, the terminating semicolon and what follows it are left out.
     * A statement made of terminators alone has no body and yields null.
     */
    public function body(): ?Span
    {
        $start = null;
        $end = null;
        foreach ($this->statement->tree()->tokens() as $token) {
            if ($token->name === 'SEMI') {
                continue;
            }
            $start ??= $token->offset;
            $end = $token->end();
        }

        return $start === null || $end === null ? null : new Span($start, $end);
    }

    /**
     * Returns the statement text without its terminator, or an empty string when it has no body.
     */
    public function withoutTerminator(): string
    {
        return $this->body()?->slice($this->statement->toString()) ?? '';
    }
}
