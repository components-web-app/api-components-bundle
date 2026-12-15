<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Session;

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;

final readonly class SignOutEverywhere
{
    public function __construct(
        private RefreshTokenStorageInterface $storage,
        private TwoFactorStore $twoFactorStore,
        private AuditLog $auditLog,
        private ?Connections $connections = null,
    ) {
    }

    public function signOut(AbstractUser $user): void
    {
        $this->storage->expireAll($user);
        $this->twoFactorStore->bumpStamp($user);
        $this->connections?->disconnectAll($user, Connections::REASON_SIGNED_OUT_EVERYWHERE);
        $this->auditLog->record(AuditLog::SIGN_OUT_EVERYWHERE, $user);
    }
}
