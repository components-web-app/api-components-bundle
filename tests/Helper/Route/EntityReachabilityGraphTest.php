<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Route;

use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Helper\Route\EntityReachabilityGraph;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;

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
