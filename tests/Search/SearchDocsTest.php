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
use Artigo\Session\Search\SearchResult;
use Artigo\Session\Search\SessionHit;
use Artigo\Session\Search\SessionIndex;

/**
 * The code of docs/search.md, run as written against sessions of the test's
 * prefix.
 */
final class SearchDocsTest extends IndexTestCase
{
    /**
     * Each query the section "Queries" builds, counted in turn: alice and
     * bob are Smiths, alice was last used at 1000, the others later.
     */
    public function testEachQueryOfTheDocsFindsItsSessions(): void
    {
        $this->plantUser('alice', 'Alice Smith', 1000);
        $this->plantUser('bob', 'Bob Smith', 2000);
        $this->plantUser('carol', 'Carol Stone', 3000);
        $index = $this->index(['user_id' => IndexField::tag('user_id'), 'name' => IndexField::text(['profile', 'name']), 'last_used' => IndexField::lastUsed(true)]);
        self::ready($index);
        $counts = [];

        foreach (self::statements(self::docBlock('Queries')) as $statement) {
            $query = self::evaluate('use Artigo\Session\Search\SessionIndex; '.$statement, ['userId' => 'alice', 'words' => 'smith alice', 'since' => 1000])['query'] ?? null;
            self::assertIsString($query, $statement);
            $counts[] = $index->count($query);
        }

        // alice; alice or bob; alice's words; every one since 1000; and not
        // alice; every session
        self::assertSame([1, 2, 1, 3, 2, 3], $counts);
    }

    /**
     * The section "Results" as a whole, on 150 sessions: its page from the
     * 41st on holds the 20 used before, and its loop ends every session, more
     * than one page of ids holds.
     */
    public function testTheResultsOfTheDocsAreRead(): void
    {
        for ($i = 1; $i <= 150; ++$i) {
            $this->plantUser('user'.$i, 'User '.$i, 1000 + $i);
        }

        $index = $this->index(['user_id' => IndexField::tag('user_id'), 'last_used' => IndexField::lastUsed(true)]);
        self::ready($index);

        $left = self::evaluate(self::docBlock('Results'), ['index' => $index, 'store' => $this->store(), 'query' => '*']);

        $page = $left['page'] ?? null;
        self::assertInstanceOf(SearchResult::class, $page);
        self::assertSame(150, $page->total);
        self::assertSame(array_map(static fn (int $i): string => 'user'.$i, range(110, 91)), array_map(static fn (SessionHit $hit): mixed => $hit->attributes['user_id'] ?? null, $page->hits));
        self::assertSame([], $left['ids'] ?? null, 'the loop ran until no id was left');
        self::assertSame(0, $index->count('*'), 'every session is ended');
    }

    /**
     * The section "Without the framework" as a whole, on the test's prefix:
     * the deploy makes the index and drops the one of earlier fields, and
     * the admin's index searches it.
     */
    public function testTheCodeWithoutTheFrameworkMakesAndSearchesTheIndex(): void
    {
        $this->plantUser('alice', 'Alice Smith', 1000);
        $earlier = $this->index(['user_id' => IndexField::tag('user_id')]);
        $earlier->create();
        $code = self::docBlock('Without the framework');
        self::assertSame(1, substr_count($code, "'app-session'"), 'the block names its prefix once');

        $left = self::evaluate(str_replace("'app-session'", var_export($this->prefix, true), $code), ['functionsRedis' => $this->redis, 'store' => $this->store(), 'userId' => 'alice']);

        $deploy = $left['deploy'] ?? null;
        $index = $left['index'] ?? null;
        self::assertInstanceOf(SessionIndex::class, $deploy);
        self::assertInstanceOf(SessionIndex::class, $index);
        self::assertSame($deploy->name(), $index->name());
        self::assertSame([$index->name()], self::indexesOf($this->redis, $this->prefix), 'the earlier index is dropped');
        self::assertSame(1, $index->count('@user_id:'.SessionIndex::tag('alice')));
    }

    /**
     * Runs the code with the variables given, as a block of the page runs
     * after the code around it; answers the variables it leaves.
     *
     * @param array<string, mixed> $variables
     *
     * @return array<string, mixed>
     */
    private static function evaluate(string $code, array $variables): array
    {
        extract($variables);
        eval($code);

        return get_defined_vars();
    }

    /**
     * A session planted past the store, in the layout it documents.
     */
    private function plantUser(string $user, string $name, int $lastUsed): void
    {
        $key = $this->prefix.':{'.self::unusedId().'}';
        $document = ['_meta' => ['c' => $lastUsed, 'u' => $lastUsed], '_sf2_attributes' => ['user_id' => $user, 'profile' => ['name' => $name]]];
        self::assertTrue($this->redis->rawCommand('JSON.SET', $key, '$', json_encode($document, \JSON_THROW_ON_ERROR)));
        self::assertTrue($this->redis->expire($key, 60));
    }

    /**
     * The first PHP block of a section of docs/search.md.
     */
    private static function docBlock(string $section): string
    {
        $doc = str_replace("\r\n", "\n", (string) file_get_contents(\dirname(__DIR__, 2).'/docs/search.md'));
        $found = preg_match('/^## '.preg_quote($section, '/').'\n.*?^```php\n(.*?)^```$/ms', $doc, $block);
        self::assertSame(1, $found, 'docs/search.md has the section and its code');

        return $block[1];
    }

    /**
     * The statements of a block, one per line, without its imports.
     *
     * @return list<string>
     */
    private static function statements(string $code): array
    {
        $statements = [];

        foreach (explode("\n", $code) as $line) {
            $line = trim(preg_replace('/;\s+\/\/ .*$/', ';', $line) ?? '');

            if ('' !== $line && !str_starts_with($line, 'use ')) {
                $statements[] = $line;
            }
        }

        return $statements;
    }
}
