<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Sql\Analysis;

use SqlSemantics\Binding\ParameterKind;
use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\Span;

/**
 * The source of an analyzed statement, read span by span with edits anchored to spans of it.
 *
 * A rewrite moves clauses of a statement into a statement of its own. Moving the text of a span keeps its
 * meaning only when nothing in it depends on its place, which positional parameters do: `?` takes the number
 * after the last parameter before it. Every `?` is therefore read as the numbered parameter `?N` it stands for,
 * which binds the same value wherever the rewrite puts it.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class SourceText
{
    /**
     * @param list<array{Span, string}> $edits Spans to read as other text; no edit lies inside another
     */
    private function __construct(private string $sql, private array $edits)
    {
    }

    /**
     * Reads the statement with every positional parameter numbered.
     *
     * Named parameters bind by name and are left alone; PDO does not allow numbered and named parameters together.
     */
    public static function of(Statement $statement): self
    {
        $edits = [];
        foreach ($statement->parameters() as $parameter) {
            if ($parameter->kind === ParameterKind::Named) {
                return new self($statement->toString(), []);
            }
            if ($parameter->kind === ParameterKind::Positional && $parameter->position !== null) {
                $edits[] = [$parameter->span, '?' . $parameter->position];
            }
        }

        return new self($statement->toString(), $edits);
    }

    /**
     * Returns a copy that also reads each given span as its replacement.
     *
     * An edit replaces the edits already inside its span, so a replacement built from a slice of this text keeps
     * them.
     *
     * @param list<array{Span, string}> $edits
     */
    public function withEdits(array $edits): self
    {
        $kept = array_values(array_filter(
            $this->edits,
            static function (array $existing) use ($edits): bool {
                foreach ($edits as [$span]) {
                    if ($span->contains($existing[0])) {
                        return false;
                    }
                }

                return true;
            },
        ));

        return new self($this->sql, [...$kept, ...$edits]);
    }

    /**
     * Returns the text of a span with the edits inside it applied.
     */
    public function slice(Span $span): string
    {
        $inside = array_values(array_filter($this->edits, static fn (array $edit): bool => $span->contains($edit[0])));
        usort($inside, static fn (array $left, array $right): int => $right[0]->start <=> $left[0]->start);
        $text = $span->slice($this->sql);
        foreach ($inside as [$edited, $replacement]) {
            $text = substr_replace($text, $replacement, $edited->start - $span->start, $edited->length());
        }

        return $text;
    }
}
