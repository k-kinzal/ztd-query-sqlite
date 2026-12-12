<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Sql\Transaction;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\TokenDecoder;

/**
 * Reads a transaction command from its syntax tree.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class TransactionCommand
{
    /**
     * Returns the keyword a transaction command starts with and the savepoint it names, if any.
     *
     * @return array{string|null, string|null}
     */
    public static function read(Node $command): array
    {
        $keyword = null;
        $name = null;
        foreach ($command->children as $child) {
            if ($child instanceof Token) {
                $keyword ??= $child->name;
            } elseif ($child->name === 'nm') {
                $name = TokenDecoder::name($child->tokens()[0]);
            }
        }

        return [$keyword, $name];
    }
}
