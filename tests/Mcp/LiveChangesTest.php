<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp;

use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Mcp\LiveChanges;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantToken;
use Silverback\ApiComponentsBundle\Mcp\ToolRefusedException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

#[CoversClass(LiveChanges::class)]
final class LiveChangesTest extends TestCase
{
    public static function cases(): iterable
    {
        yield 'everything given' => ['assistant', true, true, true, true];
        yield 'the site switch off' => ['assistant', true, false, true, false];
        yield 'the connection without it' => ['assistant', false, true, true, false];
        yield 'the attribute not a boolean' => ['assistant', 'yes', true, true, false];
        yield 'the attribute missing' => ['assistant', null, true, true, false];
        yield 'the admin cannot publish' => ['assistant', true, true, false, false];
        yield 'a signed-in admin' => ['admin', true, true, true, false];
        yield 'nobody' => [null, true, true, true, false];
    }

    #[DataProvider('cases')]
    public function test_live_changes_need_the_switch_the_connection_and_the_publishable_permission(?string $token, mixed $attribute, bool $isEnabled, bool $isGranted, bool $isAllowed): void
    {
        $liveChanges = self::liveChanges($token, $attribute, $isEnabled, $isGranted);

        self::assertSame($isAllowed, $liveChanges->isAllowed());
        try {
            $liveChanges->assertAllowed();
            self::assertTrue($isAllowed);
        } catch (ToolRefusedException $exception) {
            self::assertFalse($isAllowed);
            self::assertSame([403, 'This needs the permission to make live changes, which the admin turns on for this assistant in the CMS.'], [$exception->status, $exception->getMessage()]);
        }
    }

    public function test_an_admin_who_edits_drafts_but_cannot_publish_makes_no_live_changes(): void
    {
        self::assertFalse(self::liveChanges('assistant', true, true, false, true)->isAllowed());
    }

    private static function liveChanges(?string $kind, mixed $attribute, bool $isEnabled, bool $isGranted, bool $mayEditDrafts = false): LiveChanges
    {
        $user = new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']);
        $token = match ($kind) {
            'assistant' => new AssistantToken($user, 'assistant', ['ROLE_CMS_ADMIN']),
            'admin' => new UsernamePasswordToken($user, 'main', ['ROLE_CMS_ADMIN']),
            default => null,
        };
        if (null !== $attribute) {
            $token?->setAttribute(AssistantToken::LIVE_CHANGES, $attribute);
        }
        $storage = new TokenStorage();
        $storage->setToken($token);
        $registry = self::createStub(ManagerRegistry::class);
        $checker = self::createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(static fn (mixed $attribute): bool => $isGranted || ($mayEditDrafts && 'publish' !== (string) $attribute));

        return new LiveChanges($storage, new PublishableStatusChecker($registry, new PublishableAttributeReader($registry), $checker, 'draft', 'publish'), $isEnabled);
    }
}
