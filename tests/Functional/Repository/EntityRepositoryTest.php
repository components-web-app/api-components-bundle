<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Repository;

use Cwa\ApiBundle\Entity\Security\AttemptCount;
use Cwa\ApiBundle\Entity\Sso\SsoAuthorizationRequest;
use Cwa\ApiBundle\Entity\Sso\SsoIdentity;
use Cwa\ApiBundle\Entity\TwoFactor\TwoFactorPasskey;
use Cwa\ApiBundle\Entity\TwoFactor\TwoFactorRecoveryCode;
use Cwa\ApiBundle\Repository\Core\RefreshTokenRepository;
use Cwa\ApiBundle\Repository\Security\AttemptCountRepository;
use Cwa\ApiBundle\Repository\Sso\SsoAuthorizationRequestRepository;
use Cwa\ApiBundle\Repository\Sso\SsoIdentityRepository;
use Cwa\ApiBundle\Repository\TwoFactor\TwoFactorPasskeyRepository;
use Cwa\ApiBundle\Repository\TwoFactor\TwoFactorRecoveryCodeRepository;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\RefreshToken;
use PHPUnit\Framework\Attributes\DataProvider;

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
