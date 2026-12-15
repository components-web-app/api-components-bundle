<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security\Voter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Helper\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSetupSkip;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Voter\SiteConfigParameterVoter;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;

final class SiteConfigParameterVoterTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>, int}>
     */
    public static function writes(): iterable
    {
        yield 'a user admin writing the idle setting' => [IdleTimeout::SITE_CONFIG_KEY, [AdminRoles::USER_ADMIN], VoterInterface::ACCESS_GRANTED];
        yield 'a content admin writing the idle setting' => [IdleTimeout::SITE_CONFIG_KEY, [AdminRoles::CMS_ADMIN], VoterInterface::ACCESS_DENIED];
        yield 'a user admin writing the two-factor setup skip setting' => [TwoFactorSetupSkip::SITE_CONFIG_KEY, [AdminRoles::USER_ADMIN], VoterInterface::ACCESS_GRANTED];
        yield 'a content admin writing the two-factor setup skip setting' => [TwoFactorSetupSkip::SITE_CONFIG_KEY, [AdminRoles::CMS_ADMIN], VoterInterface::ACCESS_DENIED];
        yield 'a user admin writing the idle roles setting' => [IdleTimeout::SITE_CONFIG_ROLES_KEY, [AdminRoles::USER_ADMIN], VoterInterface::ACCESS_GRANTED];
        yield 'a content admin writing the idle roles setting' => [IdleTimeout::SITE_CONFIG_ROLES_KEY, [AdminRoles::CMS_ADMIN], VoterInterface::ACCESS_DENIED];
        yield 'a content admin writing another key' => ['siteName', [AdminRoles::CMS_ADMIN], VoterInterface::ACCESS_GRANTED];
        yield 'anyone writing a parameter with no key' => ['', [], VoterInterface::ACCESS_GRANTED];
    }

    /**
     * @param list<string> $granted
     */
    #[DataProvider('writes')]
    public function test_writing_a_key_needs_the_role_it_names(string $key, array $granted, int $vote): void
    {
        $parameter = new SiteConfigParameter();
        '' !== $key && $parameter->setKey($key);

        self::assertSame($vote, $this->voter($granted)->vote(new NullToken(), $parameter, [SiteConfigParameterVoter::WRITE]));
    }

    public function test_the_idle_setting_is_not_written_without_a_signed_in_user(): void
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willThrowException(new AuthenticationCredentialsNotFoundException());

        self::assertSame(VoterInterface::ACCESS_DENIED, (new SiteConfigParameterVoter("is_granted('ROLE_CMS_ADMIN')", $checker))->vote(new NullToken(), (new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_KEY), [SiteConfigParameterVoter::WRITE]));
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function reads(): iterable
    {
        yield 'a content admin' => [['permission'], VoterInterface::ACCESS_GRANTED];
        yield 'anyone else' => [[], VoterInterface::ACCESS_DENIED];
    }

    /**
     * @param list<string> $granted
     */
    #[DataProvider('reads')]
    public function test_reading_needs_the_configured_permission(array $granted, int $vote): void
    {
        self::assertSame($vote, $this->voter($granted)->vote(new NullToken(), (new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_KEY), [SiteConfigParameterVoter::NAME]));
    }

    public function test_reading_abstains_when_no_permission_is_configured(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, (new SiteConfigParameterVoter('', $this->createStub(AuthorizationCheckerInterface::class)))->vote(new NullToken(), new SiteConfigParameter(), [SiteConfigParameterVoter::NAME]));
    }

    public function test_it_abstains_for_anything_else(): void
    {
        self::assertSame(
            [VoterInterface::ACCESS_ABSTAIN, VoterInterface::ACCESS_ABSTAIN],
            [$this->voter([])->vote(new NullToken(), new \stdClass(), [SiteConfigParameterVoter::WRITE]), $this->voter([])->vote(new NullToken(), new SiteConfigParameter(), ['other'])],
        );
    }

    /**
     * @param list<string> $granted
     */
    private function voter(array $granted): SiteConfigParameterVoter
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(static fn (mixed $attribute): bool => \in_array($attribute instanceof Expression ? 'permission' : $attribute, $granted, true));

        return new SiteConfigParameterVoter("is_granted('ROLE_CMS_ADMIN')", $checker);
    }
}
