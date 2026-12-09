<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DataProcessor\StateProcessor;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GraphQl\Mutation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\ContentWriteSecurityResourceMetadataCollectionFactory;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\DraftWriteStateProcessor;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Helper\Publishable\DraftWriteGuard;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\Publishable\PublishableDatabaseTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class DraftWriteStateProcessorTest extends TestCase
{
    use PublishableDatabaseTrait;

    protected function setUp(): void
    {
        $this->setUpPublishableDatabase();
    }

    private function processor(ProcessorInterface $inner): DraftWriteStateProcessor
    {
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturnCallback(static fn (mixed $attribute): bool => "is_granted('ROLE_CMS_ADMIN')" !== (string) $attribute);
        $checker = new PublishableStatusChecker($this->registry, new PublishableAttributeReader($this->registry), $authorizationChecker, "is_granted('ROLE_CMS_EDITOR')", "is_granted('ROLE_CMS_ADMIN')");

        return new DraftWriteStateProcessor($inner, new DraftWriteGuard($checker, $this->registry));
    }

    public function test_a_content_write_the_guard_refuses_never_reaches_the_inner_processor(): void
    {
        $inner = $this->createMock(ProcessorInterface::class);
        $inner->expects(self::never())->method('process');

        $this->expectException(AccessDeniedHttpException::class);
        $this->expectExceptionMessage(DraftWriteGuard::NEW_DRAFT_ONLY);

        $this->processor($inner)->process(new ComponentPosition(), new Post(), [], ['request' => new Request()]);
    }

    public function test_the_write_is_checked_without_a_request(): void
    {
        $this->expectException(AccessDeniedHttpException::class);

        $this->processor($this->createStub(ProcessorInterface::class))->process(new ComponentPosition(), new Post(), [], ['request' => 'not a request']);
    }

    /**
     * @return iterable<string, array{mixed, Operation}>
     */
    public static function unchecked(): iterable
    {
        yield 'a read' => [new ComponentPosition(), new Get()];
        yield 'an operation that is not HTTP' => [new ComponentPosition(), new Mutation()];
        yield 'an operation opted out of the content write security' => [new ComponentPosition(), new Post(extraProperties: [ContentWriteSecurityResourceMetadataCollectionFactory::OPT_OUT_EXTRA_PROPERTY => false])];
        yield 'a resource that is not content' => [new User(), new Delete()];
        yield 'no object' => [null, new Post()];
    }

    #[DataProvider('unchecked')]
    public function test_the_write_reaches_the_inner_processor_unchecked_for(mixed $data, Operation $operation): void
    {
        $inner = $this->createMock(ProcessorInterface::class);
        $inner->expects(self::once())->method('process')->with($data, $operation, ['id' => 1], [])->willReturn('processed');

        self::assertSame('processed', $this->processor($inner)->process($data, $operation, ['id' => 1], []));
    }

    public function test_a_write_the_guard_allows_reaches_the_inner_processor(): void
    {
        $component = new DummyComponent();
        $inner = $this->createMock(ProcessorInterface::class);
        $inner->expects(self::once())->method('process')->with($component)->willReturn('processed');

        self::assertSame('processed', $this->processor($inner)->process($component, new Patch(), [], []));
    }
}
