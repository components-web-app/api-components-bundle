<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Utility;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Utility\CacheTag;

final class CacheTagTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function tags(): iterable
    {
        yield 'a resource IRI' => ['/_/routes//about-us', null];
        yield 'a grouping key' => ['manifest:/_/pages/1', null];
        yield 'the rendered HTML flag' => ['cwa-html', null];
        yield 'an empty tag' => ['', CacheTag::EMPTY_MESSAGE];
        yield 'a tag with a space' => ['/one /two', CacheTag::SPLIT_MESSAGE];
        yield 'a tag with a tab' => ["/one\t/two", CacheTag::SPLIT_MESSAGE];
        yield 'a tag with a newline' => ["/one\n", CacheTag::SPLIT_MESSAGE];
        yield 'a tag with a comma' => ['/one,/two', CacheTag::SPLIT_MESSAGE];
        yield 'a single space' => [' ', CacheTag::SPLIT_MESSAGE];
    }

    #[DataProvider('tags')]
    public function test_a_tag_is_refused_only_when_it_is_empty_or_the_purge_header_would_split_it(string $tag, ?string $violation): void
    {
        self::assertSame($violation, CacheTag::violation($tag));
    }
}
