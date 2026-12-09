<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Serializer\ContextBuilder;

use ApiPlatform\State\SerializerContextBuilderInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Serializer\ContextBuilder\ComponentPositionContextBuilder;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class ComponentPositionContextBuilderTest extends TestCase
{
    private const string DRAFT = "is_granted('ROLE_DRAFTER')";

    private function builder(string $resourceClass, ?User $user, bool $mayEditDrafts): ComponentPositionContextBuilder
    {
        $decorated = $this->createStub(SerializerContextBuilderInterface::class);
        $decorated->method('createFromRequest')->willReturn(['resource_class' => $resourceClass, 'groups' => ['Inner']]);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturnCallback(static fn (mixed $attribute): bool => $mayEditDrafts && \in_array((string) $attribute, [self::DRAFT, '(' . self::DRAFT . ") or (is_granted('ROLE_PUBLISHER'))"], true));
        $registry = $this->createStub(ManagerRegistry::class);

        return new ComponentPositionContextBuilder($decorated, new RoleHierarchy(['ROLE_CMS_ADMIN' => ['ROLE_USER']]), $security, new PublishableStatusChecker($registry, new PublishableAttributeReader($registry), $authorizationChecker, self::DRAFT, "is_granted('ROLE_PUBLISHER')"));
    }

    private static function user(string ...$roles): User
    {
        $user = new User();
        $user->setRoles($roles);

        return $user;
    }

    /**
     * @return iterable<string, array{bool, ?User, bool, list<string>}>
     */
    public static function contexts(): iterable
    {
        yield 'an anonymous read' => [true, null, false, ['Inner', 'ComponentPosition:read']];
        yield 'a read by a user' => [true, self::user('ROLE_USER'), false, ['Inner', 'ComponentPosition:read', 'ComponentPosition:read:role_user']];
        yield 'a read by someone who may edit drafts' => [true, self::user('ROLE_DRAFTER'), true, ['Inner', 'ComponentPosition:read', 'ComponentPosition:read:role_drafter', 'ComponentPosition:read:draft']];
        yield 'a read by an admin' => [true, self::user('ROLE_CMS_ADMIN'), true, ['Inner', 'ComponentPosition:read', 'ComponentPosition:read:role_cms_admin', 'ComponentPosition:read:role_user', 'ComponentPosition:read:draft']];
        yield 'a write by someone who may edit drafts' => [false, self::user('ROLE_DRAFTER'), true, ['Inner', 'ComponentPosition:write', 'ComponentPosition:write:role_drafter']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('contexts')]
    public function test_a_position_read_by_someone_who_may_edit_drafts_carries_the_draft_group(bool $normalization, ?User $user, bool $mayEditDrafts, array $expected): void
    {
        self::assertSame(['resource_class' => ComponentPosition::class, 'groups' => $expected], $this->builder(ComponentPosition::class, $user, $mayEditDrafts)->createFromRequest(new Request(), $normalization));
    }

    public function test_another_resource_is_left_as_it_is(): void
    {
        self::assertSame(['resource_class' => Page::class, 'groups' => ['Inner']], $this->builder(Page::class, self::user('ROLE_DRAFTER'), true)->createFromRequest(new Request(), true));
    }
}
