<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\Route;

use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Helper\Route\EntityReachabilityGraph;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageData;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EntityReachabilityGraph::class)]
final class EntityReachabilityGraphTest extends TestCase
{
    public function test_the_template_of_page_data_is_its_page_and_a_page_has_none(): void
    {
        $graph = new EntityReachabilityGraph($this->createStub(ManagerRegistry::class), static fn (): bool => true);
        $template = new Page();
        $pageData = new PageData();
        $pageData->page = $template;

        self::assertSame($template, $graph->templateOf($pageData));
        self::assertNull($graph->templateOf(new PageData()));
        self::assertNull($graph->templateOf($template));
    }
}
