<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mercure;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GrantedUrlPatternTest extends TestCase
{
    #[DataProvider('topics')]
    public function test_a_topic_matches_a_pattern_as_on_the_hub(string $pattern, string $topic, bool $matches): void
    {
        self::assertSame($matches, new GrantedUrlPattern($pattern)->matches($topic));
    }

    public static function topics(): iterable
    {
        $merged = 'https://a.com/_api/(_/(?:layouts|pages)|users)/:id\\?{draft=1}?';
        yield 'a merged name' => [$merged, 'https://a.com/_api/_/pages/1', true];
        yield 'a merged name with the optional query' => [$merged, 'https://a.com/_api/_/pages/1?draft=1', true];
        yield 'a merged name with another query' => [$merged, 'https://a.com/_api/_/pages/1?draft=10', false];
        yield 'a name that is not merged' => [$merged, 'https://a.com/_api/_/routes/1', false];
        yield 'a merged name under another prefix' => [$merged, 'https://a.com/_api/pages/1', false];
        yield 'a path in the id' => [$merged, 'https://a.com/_api/_/pages/1/2', false];
        yield 'another host' => [$merged, 'https://b.com/_api/_/pages/1', false];
        yield 'an empty query' => ['https://a.com/pages/:id\\?', 'https://a.com/pages/1', true];
        yield 'a query the pattern excludes' => ['https://a.com/pages/:id\\?', 'https://a.com/pages/1?draft=1', false];
        yield 'any query when the pattern names none' => ['https://a.com/pages/:id', 'https://a.com/pages/1?draft=1', true];
    }

    public function test_a_wildcard_is_refused_rather_than_read_as_a_literal(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new GrantedUrlPattern('https://a.com/*');
    }
}
