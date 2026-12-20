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

use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\Mcp\SignInTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @phpstan-import-type Access from RoleAccessTrait
 */
final class AssistantRoleAccessTableTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use RoleAccessTrait;
    use SignInTrait;

    private const array ROUTES_OF_THE_TEST_SERVER = ['GET /other-mcp', 'POST /other-mcp', 'DELETE /other-mcp', 'OPTIONS /other-mcp'];
    private const string MISSING_ID = '00000000-0000-4000-8000-000000000000';

    /**
     * @return array<string, list<Access>>
     */
    private static function table(): array
    {
        return [
            'GET /_/assistant_authorization_requests/{id}' => [self::only(self::PUBLISH_PERMISSION, 'request')],
            'POST /_/assistant_authorization_requests/{id}/decision' => [self::only(self::PUBLISH_PERMISSION, 'request')],
            'GET /_/assistant_connections' => [self::only(self::PUBLISH_PERMISSION)],
            'PATCH /_/assistant_connections/{id}' => [self::only(self::PUBLISH_PERMISSION, 'missing', 404)],
            'DELETE /_/assistant_connections/{id}' => [self::only(self::PUBLISH_PERMISSION, 'missing', 404)],
            'POST /_/assistant_allowed_hosts' => [self::only(self::PUBLISH_PERMISSION)],
            'DELETE /_/assistant_allowed_hosts/{id}' => [self::only(self::PUBLISH_PERMISSION, 'missing', 404)],

            'GET /mcp' => [self::sameAnswerForEveryone(401)],
            'POST /mcp' => [self::sameAnswerForEveryone(401)],
            'DELETE /mcp' => [self::sameAnswerForEveryone(401)],
            'OPTIONS /mcp' => [self::sameAnswerForEveryone(401)],
            'GET /_/restore_versions/{id}' => [self::sameAnswerForEveryone(404)],
            'GET /_/assistant_oauth/authorize' => [self::sameAnswerForEveryone(400)],
            'POST /_/assistant_oauth/token' => [self::sameAnswerForEveryone(400)],
            'GET /.well-known/oauth-protected-resource{path}' => [self::sameAnswerForEveryone(200)],
            'GET /.well-known/oauth-authorization-server{path}' => [self::sameAnswerForEveryone(200)],
        ];
    }

    public function test_every_operation_the_assistant_adds_has_an_expected_access_for_each_role(): void
    {
        static::bootKernel();
        $withoutTheAssistant = self::routedOperations();
        self::createSignInClient();

        self::assertEachOperationIsListed(array_keys(array_diff_key(self::routedOperations(), $withoutTheAssistant, array_flip(self::ROUTES_OF_THE_TEST_SERVER))), array_keys(self::table()));
    }

    #[DataProvider('roles')]
    public function test_a_role_gets_only_what_the_table_allows(string $role): void
    {
        $client = self::createSignInClient();
        $id = self::startAuthorization($client);
        if (self::ANONYMOUS !== $role) {
            self::signIn($client, [$role]);
        }
        $csrfTokens = array_map(static fn (string $path): ?string => $client->request('GET', $path)->toArray(false)['csrfToken'] ?? null, [
            '' => '/_/assistant_connections',
            'missing' => '/_/assistant_connections',
            'request' => '/_/assistant_authorization_requests/' . $id,
        ]);

        self::assertRoleGetsExpectedAccess(self::table(), $role, $client, static fn (string $method, string $path, array $access): ResponseInterface => $client->request(
            $method,
            strtr($path, ['{id}' => 'request' === $access['on'] ? $id : self::MISSING_ID, 'resource{path}' => 'resource/mcp', '{path}' => '']),
            \in_array($method, ['GET', 'DELETE', 'OPTIONS'], true) ? [] : self::json(['csrfToken' => $csrfTokens[$access['on']], 'approved' => false, 'host' => 'assistant.example.org', 'liveChanges' => false]),
        ));
    }
}
