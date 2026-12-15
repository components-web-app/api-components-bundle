<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security\Voter;

use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Helper\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSetupSkip;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class SiteConfigParameterVoter extends Voter
{
    public const NAME = 'read_site_config';
    public const string WRITE = 'write_site_config';
    public const array KEY_ROLES = [IdleTimeout::SITE_CONFIG_KEY => AdminRoles::USER_ADMIN, IdleTimeout::SITE_CONFIG_ROLES_KEY => AdminRoles::USER_ADMIN, TwoFactorSetupSkip::SITE_CONFIG_KEY => AdminRoles::USER_ADMIN];

    public function __construct(private readonly string $permission, private readonly AuthorizationCheckerInterface $authorizationChecker)
    {
    }

    protected function supports($attribute, $subject): bool
    {
        return $subject instanceof SiteConfigParameter && ((self::NAME === $attribute && $this->permission) || self::WRITE === $attribute);
    }

    /**
     * @param SiteConfigParameter $subject
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (self::NAME === $attribute) {
            return $this->isGranted(new Expression($this->permission));
        }
        $role = self::KEY_ROLES[(string) $subject->getKey()] ?? null;

        return null === $role || $this->isGranted($role);
    }

    private function isGranted(Expression|string $attribute): bool
    {
        try {
            return $this->authorizationChecker->isGranted($attribute);
        } catch (AuthenticationCredentialsNotFoundException $e) {
            return false;
        }
    }
}
