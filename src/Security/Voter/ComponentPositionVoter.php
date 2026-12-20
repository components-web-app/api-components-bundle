<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Security\Voter;

use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<string, ComponentPosition>
 */
final class ComponentPositionVoter extends Voter
{
    public const string READ_POSITION = 'read_position';

    public function __construct(private readonly PublishableStatusChecker $publishableStatusChecker)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::READ_POSITION === $attribute && $subject instanceof ComponentPosition;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        return !$subject->isBinned() || $this->publishableStatusChecker->isGranted(ComponentPosition::class);
    }
}
