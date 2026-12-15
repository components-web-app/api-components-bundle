<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\TwoFactor;

use ApiPlatform\Test\Client;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\FailedCodeLimiter;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TotpAuthenticator;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\RefreshToken;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;

trait TwoFactorTrait
{
    protected const string BASE = 'https://example.com';

    /**
     * @return array{secret: string, recoveryCodes: list<string>}
     */
    protected static function enableTotp(User $user): array
    {
        $store = static::getContainer()->get(TwoFactorStore::class);
        $manager = static::getEntityManager();
        $managed = $manager->find(User::class, $user->getId());
        $secret = $store->startEnrolment($managed);
        $store->claimTotpStep($managed, 1);
        $codes = $store->enable($managed);
        static::rebootKernel();

        return ['secret' => $secret, 'recoveryCodes' => $codes];
    }

    protected static function totpCode(string $secret, int $offsetSteps = 0): string
    {
        if (!Clock::get() instanceof MockClock) {
            Clock::set(new MockClock());
        }

        return TotpAuthenticator::codeAt($secret, Clock::get()->now()->getTimestamp() + $offsetSteps * TotpAuthenticator::PERIOD);
    }

    protected static function signIn(Client $client, string $username = 'new_user', string $password = 'password'): void
    {
        if (null === $client->getKernelBrowser()->getServerParameter('REMOTE_ADDR', null)) {
            $client->getKernelBrowser()->setServerParameter('REMOTE_ADDR', '2001:db8:' . implode(':', str_split(bin2hex(random_bytes(4)), 4)) . '::1');
        }
        $client->request('POST', self::BASE . '/login', ['json' => ['username' => $username, 'password' => $password]]);
    }

    /**
     * @param array<string, mixed> $body
     */
    protected static function postJson(Client $client, string $path, array $body = []): void
    {
        $client->request('POST', self::BASE . $path, ['json' => $body]);
    }

    protected static function browserCookie(Client $client, string $name): ?string
    {
        return $client->getKernelBrowser()->getCookieJar()->get($name, '/2fa', 'example.com')?->getValue()
            ?? $client->getKernelBrowser()->getCookieJar()->get($name, '/', 'example.com')?->getValue();
    }

    protected static function setChallengeCookie(Client $client, string $value): void
    {
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie(TwoFactorCookies::CHALLENGE, $value, null, '/2fa', 'example.com', true));
    }

    protected static function refreshSessions(User $user): int
    {
        return (int) static::getEntityManager()->createQueryBuilder()
            ->select('COUNT(t.id)')
            ->from(RefreshToken::class, 't')
            ->where('t.user = :user')
            ->andWhere('t.expiresAt > :now')
            ->setParameter('user', $user->getId())
            ->setParameter('now', new \DateTimeImmutable())
            ->getQuery()
            ->getSingleScalarResult();
    }

    protected static function signInWithCode(Client $client, string $secret): void
    {
        static::signIn($client);
        static::postJson($client, '/2fa/verify', ['code' => static::totpCode($secret)]);
        self::assertResponseStatusCodeSame(204);
        $jwt = null;
        foreach ($client->getResponse()->getHeaders(false)['set-cookie'] ?? [] as $header) {
            if (str_starts_with($header, 'api_components=')) {
                $jwt = substr($header, 15, (int) strpos($header, ';') - 15);
            }
        }
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', (string) $jwt, null, '/', 'example.com', true));
    }

    protected static function spendAttempts(string $key, int $count, int $windowSeconds): void
    {
        $counter = static::getContainer()->get(AttemptCounter::class);
        for ($attempt = 0; $attempt < $count; ++$attempt) {
            $counter->consume($key, $count, $windowSeconds);
        }
    }

    protected static function storedAttempts(string $key): ?int
    {
        $count = static::getEntityManager()->getConnection()->fetchOne('SELECT attempt_count FROM _acb_attempt_counter WHERE attempt_key = ?', [hash('sha256', $key)]);

        return false === $count ? null : (int) $count;
    }

    protected static function wrongCodeCounts(User $user): int
    {
        return \count(array_filter(array_map(self::storedAttempts(...), FailedCodeLimiter::userKeys($user)), static fn (?int $count): bool => null !== $count));
    }

    /**
     * @return array<string, mixed>
     */
    protected static function assertTwoFactorLimit(Client $client, string $reason, int $retryAfter): array
    {
        self::assertResponseStatusCodeSame(429);
        $response = $client->getResponse();
        self::assertSame('application/problem+json', $response->getHeaders(false)['content-type'][0]);
        self::assertSame('no-store, private', $response->getHeaders(false)['cache-control'][0]);
        self::assertEqualsWithDelta($retryAfter, (int) $response->getHeaders(false)['retry-after'][0], 5);
        $body = $response->toArray(false);
        self::assertSame($reason, $body['reason']);
        self::assertSame(429, $body['status']);

        return $body;
    }

    protected static function reloadUser(User $user): User
    {
        $manager = static::getEntityManager();
        $manager->clear();

        return $manager->find(User::class, $user->getId());
    }
}
