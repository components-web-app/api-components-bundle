<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Doctrine\Extension\ORM;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use Cwa\ApiBundle\Doctrine\Extension\ORM\StableOrderExtension;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\OrderBy;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StableOrderExtensionTest extends TestCase
{
    /**
     * @param list<array{string, string}> $orders
     * @param list<string>                $expected
     */
    #[DataProvider('orders')]
    public function test_the_id_breaks_ties_in_the_direction_of_the_last_order(array $orders, array $expected): void
    {
        self::assertSame($expected, $this->ordersAfter(Page::class, $orders));
    }

    /**
     * @return iterable<string, array{list<array{string, string}>, list<string>}>
     */
    public static function orders(): iterable
    {
        yield 'no order' => [[], ['o.id ASC']];
        yield 'ascending' => [[['o.title', 'ASC']], ['o.title ASC', 'o.id ASC']];
        yield 'descending' => [[['o.title', 'DESC']], ['o.title DESC', 'o.id DESC']];
        yield 'nulls last, then descending' => [[['rank', 'ASC'], ['r.path', 'DESC']], ['rank ASC', 'r.path DESC', 'o.id DESC']];
        yield 'already ordered by id' => [[['o.title', 'DESC'], ['o.id', 'ASC']], ['o.title DESC', 'o.id ASC']];
        yield 'ordered by another id' => [[['r.id', 'ASC']], ['r.id ASC', 'o.id ASC']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('resourceClasses')]
    public function test_only_lists_of_pages_page_data_layouts_and_routes_are_changed(string $resourceClass, array $expected): void
    {
        self::assertSame($expected, $this->ordersAfter($resourceClass, []));
    }

    /**
     * @return iterable<string, array{class-string, list<string>}>
     */
    public static function resourceClasses(): iterable
    {
        yield 'a page' => [Page::class, ['o.id ASC']];
        yield 'page data' => [PageData::class, ['o.id ASC']];
        yield 'a layout' => [Layout::class, ['o.id ASC']];
        yield 'a route' => [Route::class, ['o.id ASC']];
        yield 'a component' => [DummyComponent::class, []];
    }

    /**
     * @param class-string                $resourceClass
     * @param list<array{string, string}> $orders
     *
     * @return list<string>
     */
    private function ordersAfter(string $resourceClass, array $orders): array
    {
        $queryBuilder = (new QueryBuilder($this->createStub(EntityManagerInterface::class)))->select('o')->from($resourceClass, 'o');
        foreach ($orders as [$sort, $direction]) {
            $queryBuilder->addOrderBy($sort, $direction);
        }

        (new StableOrderExtension())->applyToCollection($queryBuilder, new QueryNameGenerator(), $resourceClass);

        return array_merge(...array_map(static fn (OrderBy $order): array => $order->getParts(), $queryBuilder->getDQLPart('orderBy')));
    }
}
