<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\RefreshToken\Storage;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @author Vincent Chalamon <vincent@les-tilleuls.coop>
 */
interface RefreshTokenStorageInterface
{
    public function create(UserInterface $user, string $sessionId): void;

    public function extend(UserInterface $user, string $sessionId, ?\DateTimeImmutable $notAfter = null): bool;

    public function expire(UserInterface $user, string $sessionId): void;

    public function expireAll(UserInterface $user, ?string $exceptSessionId = null): void;

    public function findLive(UserInterface $user, string $sessionId): ?LiveSession;

    public function recordActivity(UserInterface $user, string $sessionId, \DateTimeImmutable $at): void;

    public function expireAllUsers(): void;
}
