<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\HttpCache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Helper\Route\Reachability;
use Silverback\ApiComponentsBundle\HttpCache\PublicContentRows;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;

#[CoversClass(PublicContentRows::class)]
final class PublicContentRowsTest extends TestCase
{
    public function test_children_are_the_rows_whose_parent_exists(): void
    {
        $rows = self::rows([
            'top' => [],
            'first' => ['parent' => 'top'],
            'second' => ['parent' => 'top'],
            'orphan' => ['parent' => 'gone'],
        ]);

        self::assertSame(['first', 'second'], $rows->childrenOf('top'));
        self::assertSame([], $rows->childrenOf('first'));
        self::assertSame([], $rows->childrenOf('gone'));
    }

    public function test_template_users_are_the_rows_using_an_existing_page_as_their_template(): void
    {
        $rows = self::rows([
            'template' => [],
            'data' => ['class' => PageData::class, 'template' => 'template'],
            'other' => ['class' => PageData::class, 'template' => 'template'],
            'onData' => ['class' => PageData::class, 'template' => 'data'],
            'missing' => ['class' => PageData::class, 'template' => 'gone'],
        ]);

        self::assertSame(['data', 'other'], $rows->templateUsersOf('template'));
        self::assertSame([], $rows->templateUsersOf('data'));
        self::assertSame([], $rows->templateUsersOf('gone'));
    }

    public function test_the_downward_walk_over_rows_agrees_with_the_upward_one(): void
    {
        $rows = self::rows([
            'section' => [],
            'template' => ['parent' => 'section'],
            'data' => ['class' => PageData::class, 'template' => 'template'],
            'child' => ['parent' => 'data', 'routePath' => '/child', 'liveAt' => new \DateTimeImmutable('2000-01-01T00:00:00+00:00')],
            'hidden' => ['routePath' => '/hidden'],
        ]);

        $readable = array_keys(Reachability::readableFrom($rows, array_filter(['section', 'template', 'data', 'child', 'hidden'], static fn (string $id): bool => Reachability::isSource($rows, $id))));
        $walked = array_values(array_filter(['section', 'template', 'data', 'child', 'hidden'], static fn (string $id): bool => Reachability::isReadable($rows, $id)));

        sort($readable);
        self::assertSame(['child', 'data', 'template'], $readable);
        self::assertSame(['template', 'data', 'child'], $walked);
    }

    /**
     * @param array<string, array<string, mixed>> $pages
     */
    private static function rows(array $pages): PublicContentRows
    {
        return new PublicContentRows(array_map(static fn (array $page): array => $page + [
            'class' => Page::class,
            'parent' => null,
            'template' => null,
            'layout' => null,
            'routePath' => null,
            'liveAt' => null,
            'liveUntil' => null,
            'routeIsRestricted' => false,
            'isReachableWithoutRoute' => false,
        ], $pages));
    }
}
