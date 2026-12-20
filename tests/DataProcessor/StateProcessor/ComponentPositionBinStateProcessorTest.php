<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\DataProcessor\StateProcessor;

use ApiPlatform\Metadata\Post;
use Cwa\ApiBundle\DataProcessor\StateProcessor\ComponentPositionBinStateProcessor;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Helper\ComponentBin\ComponentBinHelperTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ComponentPositionBinStateProcessorTest extends TestCase
{
    use ComponentBinHelperTrait;

    public function test_the_operation_says_whether_to_bin_or_to_restore(): void
    {
        $processor = new ComponentPositionBinStateProcessor($this->componentBin());
        $position = new ComponentPosition();
        $position->component = new DummyComponent();
        $position->componentGroup = new ComponentGroup();

        self::assertSame($position, $processor->process($position, self::operation('bin')));
        self::assertTrue($position->isBinned());
        self::assertSame($position, $processor->process($position, self::operation('restore')));
        self::assertFalse($position->isBinned());
    }

    public function test_no_position_is_a_404(): void
    {
        $this->expectException(NotFoundHttpException::class);

        new ComponentPositionBinStateProcessor($this->componentBin())->process(null, self::operation('bin'));
    }

    private static function operation(string $action): Post
    {
        return new Post(extraProperties: [ComponentPositionBinStateProcessor::OPERATION_EXTRA_PROPERTY => $action]);
    }
}
