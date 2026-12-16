<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso;

use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoAuthorizationRequest;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SecretBox;
use Silverback\ApiComponentsBundle\Repository\Sso\SsoAuthorizationRequestRepository;
use Silverback\ApiComponentsBundle\Security\DerivedKey;

final readonly class AuthorizationRequests
{
    public const int LIFETIME = 600;
    public const string PURPOSE = 'cwa-sso-authorization-request';

    private SecretBox $box;

    public function __construct(private SsoAuthorizationRequestRepository $requests, private ClockInterface $clock, #[\SensitiveParameter] string $secret)
    {
        $this->box = new SecretBox(DerivedKey::from($secret, self::PURPOSE));
    }

    /**
     * @return array{state: string, codeChallenge: string, nonce: string}
     */
    public function start(string $provider, string $purpose, string $redirectPath, ?AbstractUser $user = null): array
    {
        $now = $this->clock->now();
        $this->requests->deleteExpired($now);
        $state = Pkce::randomToken();
        $verifier = Pkce::randomToken();
        $nonce = Pkce::randomToken();
        $hash = self::hash($state);
        $this->requests->save(new SsoAuthorizationRequest($hash, $provider, $purpose, $this->box->encrypt($verifier, $hash), $nonce, $redirectPath, null === $user ? null : (string) $user->getId(), $now->modify(\sprintf('+%d seconds', self::LIFETIME))));

        return ['state' => $state, 'codeChallenge' => Pkce::challenge($verifier), 'nonce' => $nonce];
    }

    public function consume(string $state): ?PendingAuthorization
    {
        $hash = self::hash($state);
        $rows = $this->requests->findByStateHash($hash);
        if (1 !== \count($rows)) {
            return null;
        }
        $deleted = $this->requests->deleteByStateHash($hash);
        $row = $rows[0];
        if (1 !== $deleted) {
            return null;
        }
        $verifier = $row['expiresAt'] instanceof \DateTimeImmutable && $row['expiresAt'] > $this->clock->now() ? $this->box->decrypt($row['codeVerifier'], $hash) : null;

        return new PendingAuthorization($row['provider'], $row['purpose'], $verifier ?? '', $row['nonce'], $row['redirectPath'], $row['userId'], null !== $verifier);
    }

    private static function hash(string $state): string
    {
        return hash('sha256', $state);
    }
}
