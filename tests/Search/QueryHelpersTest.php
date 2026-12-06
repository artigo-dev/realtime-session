<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Search;

use Artigo\Session\Search\IndexField;
use Artigo\Session\Search\SessionIndex;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The parts tag(), text() and range() build hold a value from anywhere: on a
 * real index, each matches what holds the value and nothing else, whatever
 * characters of the query's syntax the value holds.
 */
final class QueryHelpersTest extends IndexTestCase
{
    /**
     * What RediSearch's tokenizer splits a text at, as its documentation
     * lists them.
     */
    private const SEPARATORS = " \t,./(){}[]:;~!@#$%^&*-=+|'`\"<>?";

    /**
     * Values with every character of the query's syntax, quotes and braces
     * that try to close the part, spaces, unicode and long values.
     *
     * @return list<string>
     */
    private static function corpus(): array
    {
        return [
            'plain', 'Alice Smith', 'alice@example.com', 'x} | @t:{*', 'x}) | (@t:{*', '"}) | (*', 'a"b', "a'b", '{braces}', 'pi|pe', 'star*', '@at', '-minus',
            '~tilde', 'back\\slash', 'c\\d', 'a\\\\', 'hello\\-world', 'q\\ r', 'tab\\', "a\nb", "a\rb", "t\tu", "a\x0bb", "a\x0cb", ' lead', 'trail ', 'two  spaces',
            'ZÜRICH', 'zürich', '日本語 テキスト', 'a😀b', "e\u{301}", "a\u{00A0}b", "a\u{3000}b", "a\u{200B}b", 'snake_case', '%percent', '$dollar', '(paren)',
            '[bracket]', 'semi;colon', 'question?', 'equal=sign', 'plus+sign', 'hash#tag', 'amp&ersand', 'caret^', 'excl!', 'comma,list', 'dot.ted', 'slash/ed',
            '<angle>', 'back`tick', str_repeat('long ', 200), 'L'.str_repeat('x', 2_000), '1', '-1.5', 'true', 'NULL', '*', '-', '|', '()', '{}', '@t:{x}',
            'x" | @t:{*} | "', '$param', '@x:(plain)', '"plain"', '%plain%', 'plain*', 'w*', '~plain', '-plain', 'plain | alice', "x\x01y", "a\\\x01b",
            '_', '__', '_lead', 'trail_', '-_-', 'a _ b',
        ];
    }

    public function testATagMatchesExactlyTheSessionsHoldingTheValue(): void
    {
        [$index, $ids] = $this->corpusIndex();

        foreach (self::corpus() as $value) {
            if (1 === preg_match('/[\x00-\x08\x0e-\x1f\x7f]/', $value)) {
                continue;
            }

            $expected = array_keys(array_filter(self::corpus(), static fn (string $other): bool => $other === $value));

            self::assertSame(self::of($ids, $expected), self::sorted($index->ids('@t:'.SessionIndex::tag($value), 1_000)), json_encode($value, \JSON_THROW_ON_ERROR));
        }
    }

    public function testATextMatchesTheSessionsHoldingEveryWordOfTheValue(): void
    {
        [$index, $ids] = $this->corpusIndex();
        $tokens = array_map(self::tokens(...), self::corpus());
        $worded = 0;

        foreach (self::corpus() as $i => $value) {
            if ([] === $tokens[$i]) {
                continue;
            }

            ++$worded;
            $expected = array_keys(array_filter($tokens, static fn (array $other): bool => [] === array_diff($tokens[$i], $other)));

            self::assertContains($i, $expected);
            self::assertSame(self::of($ids, $expected), self::sorted($index->ids('@x:'.SessionIndex::text($value), 1_000)), json_encode($value, \JSON_THROW_ON_ERROR));
        }

        self::assertGreaterThan(60, $worded);
    }

    /**
     * A value that closes the part and starts another one, a field or a
     * wildcard, is a value all the same.
     */
    public function testAValueCannotWidenTheQuery(): void
    {
        [$index, $ids] = $this->corpusIndex();
        $all = \count(self::corpus());

        self::assertSame($all, $index->count('*'));
        self::assertSame([$ids[3]], $index->ids('@t:'.SessionIndex::tag('x} | @t:{*')));
        self::assertSame(1, $index->count('@t:'.SessionIndex::tag('*')));
        self::assertSame(0, $index->count('@t:'.SessionIndex::tag('x}', '*} | *')));
        // both words, not one or the other
        $both = array_search('plain | alice', self::corpus(), true);
        self::assertIsInt($both);
        self::assertSame([$ids[$both]], $index->ids('@x:'.SessionIndex::text('plain) | (alice')));
        self::assertSame(0, $index->count('@x:'.SessionIndex::text('-plain')) - $index->count('@x:'.SessionIndex::text('plain')));
        self::assertLessThan($all, $index->count('@x:'.SessionIndex::text('x" | @t:{*} | "')));
        // a part beside another narrows, as any part does
        self::assertSame([$ids[0]], $index->ids('@t:'.SessionIndex::tag('plain').' @x:'.SessionIndex::text('plain')));
        self::assertSame([], $index->ids('@t:'.SessionIndex::tag('x} | @t:{*').' @x:'.SessionIndex::text('plain')));
    }

    public function testATagQueryOfSeveralValuesMatchesAnyOfThem(): void
    {
        [$index, $ids] = $this->corpusIndex();

        self::assertSame(self::sorted([$ids[0], $ids[1], $ids[3]]), self::sorted($index->ids('@t:'.SessionIndex::tag('plain', 'Alice Smith', 'x} | @t:{*'))));
    }

    /**
     * The underscore, which the server reads as a syntax error alone as a
     * tag or a word, is a character of the value: alone, in a list and
     * inside a word.
     */
    public function testAnUnderscoreIsMatchedAsWritten(): void
    {
        [$index, $ids] = $this->corpusIndex();
        $at = static function (string $value) use ($ids): string {
            $position = array_search($value, self::corpus(), true);
            self::assertIsInt($position);

            return $ids[$position];
        };

        self::assertSame([$at('_')], $index->ids('@t:'.SessionIndex::tag('_')));
        self::assertSame(self::sorted([$at('plain'), $at('_')]), self::sorted($index->ids('@t:'.SessionIndex::tag('plain', '_'))));
        self::assertSame(self::sorted([$at('_'), $at('__')]), self::sorted($index->ids('@t:'.SessionIndex::tag('__', '_'))));
        self::assertSame([$at('snake_case')], $index->ids('@t:'.SessionIndex::tag('snake_case')));
        self::assertSame([$at('trail_')], $index->ids('@t:'.SessionIndex::tag('trail_')));
        // the word "_" of three texts
        self::assertSame(self::sorted([$at('_'), $at('-_-'), $at('a _ b')]), self::sorted($index->ids('@x:'.SessionIndex::text('_'))));
        self::assertSame(self::sorted([$at('_'), $at('-_-'), $at('a _ b')]), self::sorted($index->ids('@x:'.SessionIndex::text('-_-'))));
        self::assertSame([$at('_lead')], $index->ids('@x:'.SessionIndex::text('_lead')));
        self::assertSame([$at('snake_case')], $index->ids('@x:'.SessionIndex::text('snake_case')));
    }

    /**
     * A word the query would read as a number for its capital letters, "1E5"
     * or "INF", is matched as a word; a letter outside ASCII, which text()
     * leaves as written, the server folds itself.
     */
    public function testAWordOfANumbersFormIsMatchedAsAWord(): void
    {
        $values = ['1E5', '-1E5', 'INF', '-inf', 'NaN', '0x1F', '.5E3', 'École', 'ΩMEGA', 'abc'];
        $idOf = array_combine($values, array_map(fn (string $value): string => $this->liveId(['x' => $value]), $values));
        $index = $this->index(['x' => IndexField::text('x')]);
        self::ready($index);

        $queries = [
            '1E5' => ['1E5', '-1E5'],
            '-1e5' => ['1E5', '-1E5'],
            'INF' => ['INF', '-inf'],
            '+INF' => ['INF', '-inf'],
            'NAN' => ['NaN'],
            '0X1F' => ['0x1F'],
            '.5E3' => ['.5E3'],
            'ÉCOLE' => ['École'],
            'ωmega' => ['ΩMEGA'],
            'ABC' => ['abc'],
        ];

        foreach ($queries as $query => $matched) {
            $expected = self::sorted(array_map(static fn (string $value): string => $idOf[$value], $matched));
            self::assertSame($expected, self::sorted($index->ids('@x:'.SessionIndex::text((string) $query), 100)), (string) $query);
        }
    }

    /**
     * @return iterable<string, array{int|float}>
     */
    public static function numbers(): iterable
    {
        yield 'zero' => [0];
        yield 'a negative integer' => [-4];
        yield 'a negative float' => [-5.5];
        yield 'a tenth' => [0.1];
        yield 'a third' => [1 / 3];
        yield 'a large integer' => [9_007_199_254_740_993];
        yield 'a small float' => [1.5e-12];
        yield 'a large float' => [123_456_789.123_456_7];
    }

    #[DataProvider('numbers')]
    public function testARangeOfOneNumberMatchesExactlyThatNumber(int|float $number): void
    {
        $id = $this->liveId(['n' => $number]);
        $this->liveId(['n' => \is_int($number) ? $number + 1 : $number * 1.000_000_1 + 1e-9]);
        $index = $this->index(['n' => IndexField::numeric('n')]);
        self::ready($index);

        self::assertSame([$id], $index->ids('@n:'.SessionIndex::range($number, $number)));
    }

    public function testARangeIncludesItsEndsAndANullLeavesAnEndOpen(): void
    {
        $ids = [];

        foreach ([-2, -1, 0, 1, 2] as $n) {
            $ids[$n] = $this->liveId(['n' => $n]);
        }

        $index = $this->index(['n' => IndexField::numeric('n', true)]);
        self::ready($index);

        self::assertSame([$ids[-1], $ids[0], $ids[1]], $index->ids('@n:'.SessionIndex::range(-1, 1), sortBy: 'n'));
        self::assertSame([$ids[1], $ids[2]], $index->ids('@n:'.SessionIndex::range(1, null), sortBy: 'n'));
        self::assertSame([$ids[-2], $ids[-1]], $index->ids('@n:'.SessionIndex::range(null, -1), sortBy: 'n'));
        self::assertSame(5, $index->count('@n:'.SessionIndex::range(null, null)));
        self::assertSame(0, $index->count('@n:'.SessionIndex::range(1, -1)));
    }

    public function testTheHelpersWriteThePartsTheyDocument(): void
    {
        self::assertSame('{alice}', SessionIndex::tag('alice'));
        self::assertSame('{a | b\\ c}', SessionIndex::tag('a', 'b c'));
        self::assertSame('{x\\}\\ \\|\\ \\@t\\:\\{\\*}', SessionIndex::tag('x} | @t:{*'));
        self::assertSame('{zürich}', SessionIndex::tag('zürich'));
        self::assertSame('{a | \\_}', SessionIndex::tag('a', '_'));
        self::assertSame('(snake\\_case \\_)', SessionIndex::text('snake_case -_-'));
        self::assertSame('(alice smith)', SessionIndex::text('Alice, Smith!'));
        self::assertSame('(1e5 inf École)', SessionIndex::text('1E5 -INF École'));
        self::assertSame('(hello\\-world)', SessionIndex::text('hello\\-world'));
        self::assertSame('[-inf +inf]', SessionIndex::range(null, null));
        self::assertSame('[-5.5 10]', SessionIndex::range(-5.5, 10));
        self::assertSame('[0.1 0.3333333333333333]', SessionIndex::range(0.1, 1 / 3));
    }

    /**
     * @return iterable<string, array{\Closure(): string, string}>
     */
    public static function refusedValues(): iterable
    {
        yield 'a tag without a value' => [static fn (): string => SessionIndex::tag(), 'at least one value'];
        yield 'an empty tag' => [static fn (): string => SessionIndex::tag(''), 'non-empty UTF-8'];
        yield 'an empty tag among others' => [static fn (): string => SessionIndex::tag('a', ''), 'non-empty UTF-8'];
        yield 'a tag that is no UTF-8' => [static fn (): string => SessionIndex::tag("\xff"), 'non-empty UTF-8'];
        yield 'a tag with NUL' => [static fn (): string => SessionIndex::tag("a\0b"), 'control character'];
        yield 'a tag with another control character' => [static fn (): string => SessionIndex::tag("x\x01y"), 'control character'];
        yield 'a tag with DEL' => [static fn (): string => SessionIndex::tag("p\x7fq"), 'control character'];
        yield 'an empty text' => [static fn (): string => SessionIndex::text(''), 'hold a word'];
        yield 'a text of spaces' => [static fn (): string => SessionIndex::text("  \t "), 'hold a word'];
        yield 'a text of punctuation' => [static fn (): string => SessionIndex::text('*?! | {}'), 'hold a word'];
        yield 'a text of control characters' => [static fn (): string => SessionIndex::text("\0\x01\x7f"), 'hold a word'];
        yield 'a text that is no UTF-8' => [static fn (): string => SessionIndex::text("a\xff"), 'UTF-8'];
        yield 'an infinite range' => [static fn (): string => SessionIndex::range(\INF, null), 'finite'];
        yield 'NAN' => [static fn (): string => SessionIndex::range(null, \NAN), 'finite'];
    }

    /**
     * A value no part could match as written is refused, not sent.
     *
     * @param \Closure(): string $build
     */
    #[DataProvider('refusedValues')]
    public function testAValueNoPartMatchesIsRefused(\Closure $build, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $build();
    }

    /**
     * An index of the corpus, each value as a tag "t" and a text "x" of a
     * session of its own, and the sessions' ids in the corpus' order.
     *
     * @return array{SessionIndex, list<string>}
     */
    private function corpusIndex(): array
    {
        $ids = [];

        foreach (self::corpus() as $value) {
            $ids[] = $this->liveId(['t' => $value, 'x' => $value]);
        }

        $index = $this->index(['t' => IndexField::tag('t'), 'x' => IndexField::text('x')]);
        $status = self::ready($index);
        self::assertSame(\count($ids), $status->sessions);
        self::assertSame(0, $status->failures);

        return [$index, $ids];
    }

    /**
     * The words the server makes of a stored text, in lower case.
     *
     * @return list<string>
     */
    private static function tokens(string $value): array
    {
        $words = [''];

        for ($i = 0, $length = \strlen($value); $i < $length; ++$i) {
            $character = $value[$i];

            if ('\\' === $character) {
                $character = $value[++$i] ?? '';
            } elseif (str_contains(self::SEPARATORS, $character)) {
                $words[] = '';

                continue;
            }

            if ('' !== $character && 1 !== preg_match('/[\x00-\x1f\x7f]/', $character)) {
                $words[\count($words) - 1] .= $character;
            }
        }

        return array_values(array_unique(array_map(mb_strtolower(...), array_filter($words, static fn (string $word): bool => '' !== $word))));
    }

    /**
     * @param list<string> $ids
     * @param list<int>    $positions
     *
     * @return list<string>
     */
    private static function of(array $ids, array $positions): array
    {
        return self::sorted(array_map(static fn (int $position): string => $ids[$position], $positions));
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
