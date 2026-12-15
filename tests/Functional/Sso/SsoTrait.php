<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Sso;

use ApiPlatform\Test\Client;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoIdentity;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\MicrosoftProvider;
use Silverback\ApiComponentsBundle\Helper\Sso\StateCookie;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\SsoProviderStub;
use Symfony\Component\BrowserKit\Cookie;

trait SsoTrait
{
    protected const string API = 'https://example.com';
    protected const string FRONT_END = 'https://app.example.com';
    protected const string TENANT = '11111111-1111-4111-8111-111111111111';
    protected const string OTHER_TENANT = '22222222-2222-4222-8222-222222222222';
    protected const string OBJECT_ID = '33333333-3333-4333-8333-333333333333';

    protected static function ssoClient(): Client
    {
        $client = static::createClient();
        $client->getKernelBrowser()->followRedirects(false);
        $client->getKernelBrowser()->setServerParameter('REMOTE_ADDR', '2001:db8:' . implode(':', str_split(bin2hex(random_bytes(4)), 4)) . '::1');

        return $client;
    }

    /**
     * @return array<string, string>
     */
    protected static function start(Client $client, string $provider, ?string $redirect = null): array
    {
        $client->request('GET', self::API . '/sso/' . $provider . '/start' . (null === $redirect ? '' : '?redirect=' . rawurlencode($redirect)));
        self::assertResponseStatusCodeSame(302);

        return static::locationQuery();
    }

    /**
     * @param array<string, mixed> $claims
     */
    protected static function reauthenticate(Client $client, string $provider, array $claims = [], string $redirect = '/account'): void
    {
        $client->request('POST', self::API . '/sso/' . $provider . '/reauthenticate', ['json' => ['redirect' => $redirect]]);
        self::assertResponseIsSuccessful();
        parse_str((string) parse_url($client->getResponse()->toArray()['authorizationUrl'], \PHP_URL_QUERY), $authorization);
        static::provide($provider, array_map(strval(...), $authorization), $claims + ['auth_time' => time()]);
        static::returnFrom($client, $provider, ['code' => 'provider-code', 'state' => (string) $authorization['state']]);
    }

    protected static function location(): string
    {
        return (string) static::getClient()->getResponse()->headers->get('location');
    }

    /**
     * @return array<string, string>
     */
    protected static function locationQuery(): array
    {
        parse_str((string) parse_url(static::location(), \PHP_URL_QUERY), $query);

        return array_map(strval(...), $query);
    }

    /**
     * @param array<string, string> $query
     */
    protected static function returnFrom(Client $client, string $provider, array $query): void
    {
        $client->request('GET', self::API . '/sso/' . $provider . '/callback?' . http_build_query($query));
    }

    /**
     * @param array<string, mixed> $claims
     */
    protected static function signInWith(Client $client, string $provider, array $claims = [], ?string $redirect = null): void
    {
        $authorization = static::start($client, $provider, $redirect);
        static::provide($provider, $authorization, $claims);
        static::returnFrom($client, $provider, ['code' => 'provider-code', 'state' => $authorization['state']]);
    }

    /**
     * @param array<string, string> $authorization
     * @param array<string, mixed>  $claims
     */
    protected static function provide(string $provider, array $authorization, array $claims = []): void
    {
        SsoProviderStub::expectChallenge($authorization['code_challenge']);
        if ('github' !== $provider) {
            SsoProviderStub::willIssue($provider, array_replace(static::claimsFor($provider, $authorization['nonce']), $claims));
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected static function claimsFor(string $provider, string $nonce, string $subject = 'google-subject', string $email = 'user@example.com'): array
    {
        $now = time();
        $claims = ['sub' => $subject, 'nonce' => $nonce, 'iat' => $now, 'exp' => $now + 300];
        if ('microsoft' === $provider) {
            return $claims + ['iss' => MicrosoftProvider::BASE_URL . self::TENANT . '/v2.0', 'aud' => 'microsoft-client-id', 'tid' => self::TENANT, 'oid' => self::OBJECT_ID, 'nbf' => $now, 'email' => $email];
        }

        if (SsoProviderStub::OIDC_PROVIDER === $provider) {
            return $claims + ['iss' => SsoProviderStub::OIDC_ISSUER, 'aud' => 'acme-client-id', 'email' => $email, 'email_verified' => true];
        }

        return $claims + ['iss' => 'https://accounts.google.com', 'aud' => 'google-client-id', 'email' => $email, 'email_verified' => true];
    }

    protected static function gitHubAccount(int $id = 583231, string $email = 'user@example.com', bool $isVerified = true): void
    {
        SsoProviderStub::gitHubAccount(['id' => $id, 'login' => 'octocat'], [
            ['email' => 'octocat@users.noreply.github.com', 'primary' => false, 'verified' => true],
            ['email' => $email, 'primary' => true, 'verified' => $isVerified],
        ]);
    }

    protected static function linkIdentity(User $user, string $provider, string $subject, ?string $email = null): void
    {
        $manager = static::getEntityManager();
        $managed = $manager->find(User::class, $user->getId());
        $manager->persist(new SsoIdentity($managed, $provider, $subject, $email, new \DateTimeImmutable('-1 day')));
        $manager->flush();
        static::rebootKernel();
    }

    /**
     * @param array<string, mixed> $fields
     */
    protected static function updateUser(User $user, array $fields): void
    {
        $manager = static::getEntityManager();
        $manager->createQueryBuilder()->update(User::class, 'u')->where('u.id = :id')->setParameter('id', $user->getId(), 'uuid')
            ->set('u.' . array_key_first($fields), ':value')->setParameter('value', reset($fields))
            ->getQuery()->execute();
        foreach (\array_slice($fields, 1, null, true) as $field => $value) {
            self::updateUser($user, [$field => $value]);
        }
        $manager->clear();
    }

    /**
     * @return list<SsoIdentity>
     */
    protected static function identities(User $user): array
    {
        $manager = static::getEntityManager();
        $manager->clear();

        return array_values($manager->getRepository(SsoIdentity::class)->findBy(['user' => $user->getId()], ['provider' => 'ASC']));
    }

    protected static function setStateCookie(Client $client, string $state): void
    {
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie(StateCookie::NAME, $state, null, '/sso/', 'example.com', true));
    }

    protected static function assertLandedOnLogin(array $query): void
    {
        self::assertResponseStatusCodeSame(302);
        self::assertSame(self::FRONT_END . '/login?' . http_build_query($query, '', '&', \PHP_QUERY_RFC3986), static::location());
    }

    protected static function useJwtCookieFromResponse(Client $client): void
    {
        $cookie = null;
        foreach ($client->getResponse()->getHeaders(false)['set-cookie'] ?? [] as $header) {
            if (str_starts_with($header, 'api_components=')) {
                $cookie = substr($header, 15, (int) strpos($header, ';') - 15);
            }
        }
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', (string) $cookie, null, '/', 'example.com', true));
    }
}
