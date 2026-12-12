<?php

declare(strict_types=1);

namespace Tests\Unit\Connection\Parameter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Connection\Parameter\ParameterNumbering;

#[CoversClass(ParameterNumbering::class)]
final class ParameterNumberingTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, array<array-key, true>, list<int|string|null>}>
     */
    public static function providerParameters(): iterable
    {
        yield 'anonymous parameters count from zero' => [['?', '?', '?'], [], [0, 1, 2]];
        yield 'a number binds its index and moves the next anonymous one past it' => [['?3', '?', '?1', '?'], [], [2, 3, 0, 4]];
        yield 'a smaller number does not move the next anonymous one back' => [['?5', '?2', '?'], [], [4, 1, 5]];
        yield 'zero and non-numbers are not parameters SQLite binds' => [['?0', '?x'], [], [null, null]];
        yield 'a name is bound without its prefix when the parameters hold it so' => [[':name', '@other'], ['name' => true], ['name', '@other']];
        yield 'a name is bound with its prefix otherwise' => [[':name', '$id'], [':name' => true], [':name', '$id']];
    }

    /**
     * @param list<string> $parameters
     * @param array<array-key, true> $keys
     * @param list<int|string|null> $expected
     */
    #[DataProvider('providerParameters')]
    public function testKeyNumbersParametersAsSqliteDoes(array $parameters, array $keys, array $expected): void
    {
        $numbering = new ParameterNumbering($keys);

        self::assertSame($expected, array_map(static fn (string $parameter): int|string|null => $numbering->key($parameter), $parameters));
    }
}
