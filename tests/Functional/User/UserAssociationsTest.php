<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\User;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\ChangeHistory\Entity\ChangeHistoryEntry;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoIdentity;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorRecoveryCode;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAllowedHost;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;

final class UserAssociationsTest extends FunctionalTestCase
{
    public static function userAssociations(): iterable
    {
        yield 'a two-factor recovery code' => [TwoFactorRecoveryCode::class, false, 'CASCADE'];
        yield 'a passkey' => [TwoFactorPasskey::class, false, 'CASCADE'];
        yield 'a provider identity' => [SsoIdentity::class, false, 'CASCADE'];
        yield 'a change history entry' => [ChangeHistoryEntry::class, true, 'SET NULL'];
        yield 'an assistant connection' => [AssistantConnection::class, false, 'CASCADE'];
        yield 'an assistant allowed host' => [AssistantAllowedHost::class, false, 'CASCADE'];
    }

    #[DataProvider('userAssociations')]
    public function test_a_bundle_entity_holding_a_user_points_at_the_applications_user_class_with_its_join_column(string $class, bool $nullable, string $onDelete): void
    {
        static::bootKernel();

        $mapping = static::getEntityManager()->getClassMetadata($class)->getAssociationMapping('user');

        self::assertSame(User::class, $mapping->targetEntity);
        self::assertSame(['user_id', $nullable, $onDelete], [$mapping->joinColumns[0]->name, $mapping->joinColumns[0]->nullable, $mapping->joinColumns[0]->onDelete]);
    }
}
