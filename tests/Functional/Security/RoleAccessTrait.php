<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Security;

use ApiPlatform\Test\Client;
use Doctrine\DBAL\Connection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @phpstan-type Access array{on: string, allowed: list<string>, success: ?int, anonymous: int, signedIn: int}
 */
trait RoleAccessTrait
{
    private const string ANONYMOUS = 'anonymous';
    private const array ROLES = [self::ANONYMOUS, ...self::SIGNED_IN];
    private const array SIGNED_IN = ['ROLE_USER', 'ROLE_CMS_EDITOR', 'ROLE_CMS_ADMIN', 'ROLE_USER_ADMIN', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'];
    private const array DRAFT_PERMISSION = ['ROLE_CMS_EDITOR', ...self::PUBLISH_PERMISSION];
    private const array PUBLISH_PERMISSION = ['ROLE_CMS_ADMIN', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'];
    private const array USER_ADMIN = ['ROLE_USER_ADMIN', 'ROLE_SUPER_ADMIN'];
    private const array SUPER_ADMIN = ['ROLE_SUPER_ADMIN'];

    /**
     * @return Access
     */
    private static function everyone(string $on = '', ?int $success = null): array
    {
        return self::only(self::ROLES, $on, $success);
    }

    /**
     * @param list<string> $allowed
     *
     * @return Access
     */
    private static function only(array $allowed, string $on = '', ?int $success = null): array
    {
        return ['on' => $on, 'allowed' => $allowed, 'success' => $success, 'anonymous' => 401, 'signedIn' => 403];
    }

    /**
     * @param list<string> $allowed
     *
     * @return Access
     */
    private static function hiddenExceptFrom(array $allowed, string $on = '', ?int $success = null): array
    {
        return ['anonymous' => 404, 'signedIn' => 404] + self::only($allowed, $on, $success);
    }

    /**
     * @return Access
     */
    private static function sameAnswerForEveryone(int $status): array
    {
        return ['allowed' => [], 'anonymous' => $status, 'signedIn' => $status] + self::only([]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function roles(): iterable
    {
        foreach (self::ROLES as $role) {
            yield $role => [$role];
        }
    }

    /**
     * @param array<string, list<Access>>                         $table
     * @param \Closure(string, string, Access): ResponseInterface $send
     */
    private static function assertRoleGetsExpectedAccess(array $table, string $role, Client $client, \Closure $send): void
    {
        $cookies = $client->getKernelBrowser()->getCookieJar()->all();
        $expected = $actual = $bodies = [];
        foreach ($table as $operation => $accesses) {
            [$method, $path] = explode(' ', $operation);
            foreach ($accesses as $access) {
                $row = trim($operation . ' ' . $access['on']);
                $client->getKernelBrowser()->getCookieJar()->clear();
                array_map($client->getKernelBrowser()->getCookieJar()->set(...), $cookies);

                self::connection()->executeStatement('SAVEPOINT role_access');
                $response = $send('ANY' === $method ? 'POST' : $method, $path, $access);
                $status = $response->getStatusCode();
                self::connection()->executeStatement('ROLLBACK TO SAVEPOINT role_access');

                $expected[$row] = self::expectedAnswer($method, $access, $role);
                $actual[$row] = 'allowed' === $expected[$row] && $status < 500 && !\in_array($status, [401, 403, 404], true) ? 'allowed' : $status;
                if ($expected[$row] !== $actual[$row]) {
                    $bodies[] = $row . ': ' . substr($response->getContent(false), 0, 400);
                }
            }
        }

        self::assertSame($expected, $actual, implode("\n", $bodies));
    }

    /**
     * @param Access $access
     */
    private static function expectedAnswer(string $method, array $access, string $role): int|string
    {
        if (!\in_array($role, $access['allowed'], true)) {
            return $access[self::ANONYMOUS === $role ? 'anonymous' : 'signedIn'];
        }

        return $access['success'] ?? ['GET' => 200, 'PATCH' => 200, 'DELETE' => 204][$method] ?? 'allowed';
    }

    private static function connection(): Connection
    {
        return static::getEntityManager()->getConnection();
    }

    /**
     * @return array<string, array{name: string, class: ?string}>
     */
    private static function routedOperations(): array
    {
        $operations = [];
        foreach (static::getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            foreach ($route->getMethods() ?: ['ANY'] as $method) {
                if ('HEAD' !== $method) {
                    $operations[$method . ' ' . str_replace('.{_format}', '', $route->getPath())] = ['name' => $name, 'class' => $route->getDefault('_api_resource_class')];
                }
            }
        }

        return $operations;
    }

    /**
     * @param list<string> $routed
     * @param list<string> $listed
     */
    private static function assertEachOperationIsListed(array $routed, array $listed): void
    {
        self::assertSame([], array_values(array_diff($routed, $listed)), 'These operations have no expected access for each role. Add them to the table.');
        self::assertSame([], array_values(array_diff($listed, $routed)), 'These operations are in the table and are no longer routed.');
    }
}
