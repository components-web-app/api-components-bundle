<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\ApiPlatform\Parameter;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\QueryParameter;
use Cwa\ApiBundle\ApiPlatform\Parameter\AssociationCountSortFilter;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Tests\Helper\Publishable\PublishableDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AssociationCountSortFilterTest extends TestCase
{
    use PublishableDatabaseTrait;

    protected function setUp(): void
    {
        $this->setUpPublishableDatabase();
        foreach (['one' => 1, 'none' => 0, 'two' => 2] as $reference => $pages) {
            $layout = new Layout();
            $layout->reference = $reference;
            $entities = [$layout];
            for ($i = 0; $i < $pages; ++$i) {
                $page = new Page();
                $page->reference = $reference . $i;
                $page->isTemplate = false;
                $page->layout = $layout;
                $entities[] = $page;
            }
            foreach ($entities as $entity) {
                $entity->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
                $this->entityManager->persist($entity);
            }
        }
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('directions')]
    public function test_rows_are_sorted_by_the_size_of_the_association(string $direction, array $expected): void
    {
        $parameter = new QueryParameter(key: 'order[pageCount]', property: 'pages');
        $parameter->setValue($direction);
        $queryBuilder = $this->entityManager->createQueryBuilder()->select('o')->from(Layout::class, 'o');

        (new AssociationCountSortFilter())->apply($queryBuilder, new QueryNameGenerator(), Layout::class, null, ['parameter' => $parameter]);

        self::assertSame($expected, array_map(static fn (Layout $layout): string => $layout->reference, $queryBuilder->getQuery()->getResult()));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function directions(): iterable
    {
        yield 'ascending' => ['asc', ['none', 'one', 'two']];
        yield 'descending' => ['desc', ['two', 'one', 'none']];
        yield 'descending in upper case' => ['DESC', ['two', 'one', 'none']];
    }

    public function test_only_a_direction_is_accepted(): void
    {
        self::assertSame(['type' => 'string', 'enum' => ['asc', 'desc', 'ASC', 'DESC']], (new AssociationCountSortFilter())->getSchema(new QueryParameter()));
    }
}
