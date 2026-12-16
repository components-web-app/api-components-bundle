<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Repository;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Security\AttemptCount;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoAuthorizationRequest;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoIdentity;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorRecoveryCode;
use Silverback\ApiComponentsBundle\Repository\Core\RefreshTokenRepository;
use Silverback\ApiComponentsBundle\Repository\Security\AttemptCountRepository;
use Silverback\ApiComponentsBundle\Repository\Sso\SsoAuthorizationRequestRepository;
use Silverback\ApiComponentsBundle\Repository\Sso\SsoIdentityRepository;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorPasskeyRepository;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorRecoveryCodeRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\RefreshToken;

final class EntityRepositoryTest extends FunctionalTestCase
{
    /**
     * @return iterable<string, array{class-string, class-string}>
     */
    public static function entities(): iterable
    {
        yield 'the attempt counter' => [AttemptCount::class, AttemptCountRepository::class];
        yield 'a recovery code' => [TwoFactorRecoveryCode::class, TwoFactorRecoveryCodeRepository::class];
        yield 'a passkey' => [TwoFactorPasskey::class, TwoFactorPasskeyRepository::class];
        yield 'a provider identity' => [SsoIdentity::class, SsoIdentityRepository::class];
        yield 'a provider sign-in state' => [SsoAuthorizationRequest::class, SsoAuthorizationRequestRepository::class];
        yield 'a refresh token' => [RefreshToken::class, RefreshTokenRepository::class];
    }

    /**
     * @param class-string $entity
     */
    #[DataProvider('entities')]
    public function test_the_entity_manager_returns_the_registered_repository(string $entity, string $repository): void
    {
        static::bootKernel();

        self::assertSame(static::getContainer()->get($repository), static::getEntityManager()->getRepository($entity));
    }
}
