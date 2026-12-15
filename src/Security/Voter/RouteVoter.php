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

use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Helper\Route\RouteLiveResolver;
use Silverback\ApiComponentsBundle\HttpCache\ResponseExpiry;
use Silverback\ApiComponentsBundle\Utility\RouteSecurityPattern;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class RouteVoter extends Voter
{
    public const READ_ROUTE = 'read_route';
    private ?array $config;
    private ResourceAccessCheckerInterface $resourceAccessChecker;

    public function __construct(?array $config, ResourceAccessCheckerInterface $resourceAccessChecker, private readonly RouteLiveResolver $routeLiveResolver, private readonly ResponseExpiry $responseExpiry, private readonly string $publicationPermission = "is_granted('ROLE_CMS_ADMIN')")
    {
        $this->config = $config;
        $this->resourceAccessChecker = $resourceAccessChecker;
    }

    protected function supports($attribute, $subject): bool
    {
        return self::READ_ROUTE === $attribute && $subject instanceof Route;
    }

    /**
     * @param Route $subject
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if ($this->routeLiveResolver->isLive($subject)) {
            $this->responseExpiry->record($this->routeLiveResolver->resolveEffectiveLiveUntil($subject));
        } elseif (!$this->resourceAccessChecker->isGranted($subject::class, $this->publicationPermission)) {
            return false;
        }

        foreach ($this->config ?? [] as $routeConfig) {
            if (!$this->resourceAccessChecker->isGranted($subject::class, $routeConfig['security']) && RouteSecurityPattern::matches($routeConfig['route'], $subject->getPath())) {
                return false;
            }
        }

        return true;
    }
}
