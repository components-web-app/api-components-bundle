<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DataProvider\StateProvider;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\State\ProviderInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\ContentWriteSecurityResourceMetadataCollectionFactory;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\PublishPermissionStateProvider;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Exception\PublishPermissionRequiredException;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class PublishPermissionStateProviderTest extends TestCase
{
    private const string DRAFT = 'draft';
    private const string PUBLISH = 'publish';
    private const string EITHER = '(draft) or (publish)';

    /**
     * @param list<string> $granted
     */
    private function checker(array $granted): PublishableStatusChecker
    {
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturnCallback(static fn (mixed $attribute): bool => \in_array((string) $attribute, $granted, true));
        $registry = $this->createStub(ManagerRegistry::class);

        return new PublishableStatusChecker($registry, new PublishableAttributeReader($registry), $authorizationChecker, self::DRAFT, self::PUBLISH);
    }

    /**
     * @param list<string> $granted
     */
    private function provider(\Throwable $thrown, array $granted): PublishPermissionStateProvider
    {
        $inner = $this->createStub(ProviderInterface::class);
        $inner->method('provide')->willThrowException($thrown);

        return new PublishPermissionStateProvider($inner, $this->checker($granted));
    }

    private static function publishOnly(): Patch
    {
        return new Patch(class: Page::class, extraProperties: [ContentWriteSecurityResourceMetadataCollectionFactory::PUBLISH_ONLY_EXTRA_PROPERTY => true]);
    }

    public function test_a_drafts_only_caller_refused_a_publish_only_write_is_told_it_needs_the_permission_to_publish_whatever_the_message(): void
    {
        $denied = new AccessDeniedException('Only an admin may write this resource.');

        try {
            $this->provider($denied, [self::EITHER])->provide(self::publishOnly());
            self::fail('The write was not refused.');
        } catch (PublishPermissionRequiredException $exception) {
            self::assertSame(['publish_permission_live_change', 'Only an admin may write this resource.', $denied, 403], [$exception->reason, $exception->getMessage(), $exception->getPrevious(), $exception->getStatusCode()]);
        }
    }

    /**
     * @return iterable<string, array{HttpOperation, list<string>, \Throwable}>
     */
    public static function unchangedRefusals(): iterable
    {
        yield 'a caller who may not edit drafts' => [self::publishOnly(), [], new AccessDeniedException()];
        yield 'a caller who may publish' => [self::publishOnly(), [self::EITHER, self::PUBLISH], new AccessDeniedException()];
        yield 'an operation that is not publish only' => [new Patch(class: Page::class), [self::EITHER], new AccessDeniedException()];
        yield 'an operation marked false' => [new Patch(class: Page::class, extraProperties: [ContentWriteSecurityResourceMetadataCollectionFactory::PUBLISH_ONLY_EXTRA_PROPERTY => false]), [self::EITHER], new AccessDeniedException()];
        yield 'another kind of refusal' => [self::publishOnly(), [self::EITHER], new AccessDeniedHttpException()];
    }

    /**
     * @param list<string> $granted
     */
    #[DataProvider('unchangedRefusals')]
    public function test_any_other_refusal_is_left_as_it_is(HttpOperation $operation, array $granted, \Throwable $thrown): void
    {
        try {
            $this->provider($thrown, $granted)->provide($operation);
            self::fail('The refusal was swallowed.');
        } catch (\Throwable $exception) {
            self::assertSame($thrown, $exception);
        }
    }

    public function test_what_the_inner_provider_reads_is_returned_with_the_same_arguments(): void
    {
        $read = new \stdClass();
        $context = ['request' => null];
        $inner = $this->createMock(ProviderInterface::class);
        $inner->expects(self::once())->method('provide')->with(self::publishOnly(), ['id' => 1], $context)->willReturn($read);

        self::assertSame($read, new PublishPermissionStateProvider($inner, $this->checker([]))->provide(self::publishOnly(), ['id' => 1], $context));
    }
}
