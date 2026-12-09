<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp\SignIn;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Mcp\SignIn\ClientMetadata;
use Silverback\ApiComponentsBundle\Mcp\SignIn\ClientMetadataFetcher;
use Silverback\ApiComponentsBundle\Mcp\SignIn\InvalidSignInRequestException;
use Silverback\ApiComponentsBundle\Mcp\SignIn\RedirectUri;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(ClientMetadataFetcher::class)]
#[CoversClass(ClientMetadata::class)]
final class ClientMetadataFetcherTest extends TestCase
{
    private const string ID = 'https://assistant.example/oauth/client.json';

    public static function names(): iterable
    {
        yield 'a name' => ['Claude', 'Claude'];
        yield 'invisible and direction characters' => ["  Cl\u{202e}aude\n\u{200b}Code ", 'Cl aude Code'];
        yield 'a long name' => [str_repeat('é', 101), str_repeat('é', 100)];
        yield 'no name' => [null, 'assistant.example'];
        yield 'a blank name' => ["\u{200b} ", 'assistant.example'];
        yield 'not text' => [['a'], 'assistant.example'];
    }

    #[DataProvider('names')]
    public function test_the_name_is_readable_text(mixed $name, string $expected): void
    {
        $client = self::fetch(new MockResponse(self::document(['client_name' => $name])));

        self::assertEquals(new ClientMetadata(self::ID, $expected, 'assistant.example'), $client);
    }

    public function test_the_request_is_short_direct_and_follows_no_redirect(): void
    {
        $response = new MockResponse(self::document());
        self::fetch($response);
        $options = $response->getRequestOptions();

        self::assertSame(['GET', self::ID], [$response->getRequestMethod(), $response->getRequestUrl()]);
        self::assertSame([0, 3.0, 5.0, '*', false], [$options['max_redirects'], (float) $options['timeout'], (float) $options['max_duration'], $options['no_proxy'], $options['buffer']]);
        self::assertContains('Accept: application/json', $options['headers']);
    }

    public static function refusedIds(): iterable
    {
        foreach ([
            'http' => 'http://assistant.example/client.json',
            'http on this computer' => 'http://localhost/client.json',
            'https on this computer' => 'https://localhost/client.json',
            'an address' => 'https://169.254.169.254/latest',
            'a port' => 'https://assistant.example:8443/client.json',
            'no path' => 'https://assistant.example',
            'an empty path' => 'https://assistant.example/',
            'a query' => 'https://assistant.example/client.json?x',
            'a dot segment' => 'https://assistant.example/a/../client.json',
            'a single dot segment' => 'https://assistant.example/./client.json',
            'an encoded dot segment' => 'https://assistant.example/a/%2E%2e/client.json',
            'a trailing dot segment' => 'https://assistant.example/a/..',
            'a user' => 'https://user@assistant.example/client.json',
            'too long' => 'https://assistant.example/' . str_repeat('a', 230),
            'a name' => 'claude',
        ] as $name => $id) {
            yield $name => [$id];
        }
    }

    #[DataProvider('refusedIds')]
    public function test_another_kind_of_client_id_is_never_requested(string $id): void
    {
        $client = new MockHttpClient();
        try {
            (new ClientMetadataFetcher($client))->fetch($id, RedirectUri::fromString('https://assistant.example/callback'));
            self::fail();
        } catch (InvalidSignInRequestException $exception) {
            self::assertSame('The client_id must be the https address of a client metadata document.', $exception->getMessage());
            self::assertSame(0, $client->getRequestsCount());
        }
    }

    public function test_the_longest_client_id_is_accepted(): void
    {
        $id = str_pad('https://assistant.example/', ClientMetadataFetcher::MAX_ID_LENGTH, 'a');

        self::assertSame($id, (new ClientMetadataFetcher(new MockHttpClient(new MockResponse(self::document(['client_id' => $id])))))->fetch($id, RedirectUri::fromString('https://assistant.example/callback'))->id);
    }

    public static function refusedDocuments(): iterable
    {
        yield 'a redirect' => [new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => 'http://127.0.0.1/']]), 'could not be read'];
        yield 'not found' => [new MockResponse(self::document(), ['http_code' => 404]), 'could not be read'];
        yield 'created' => [new MockResponse(self::document(), ['http_code' => 201]), 'could not be read'];
        yield 'unreachable' => [new MockResponse('', ['error' => 'refused']), 'could not be read'];
        yield 'too large' => [new MockResponse(str_pad(self::document(), ClientMetadataFetcher::MAX_BYTES + 1)), 'too large'];
        yield 'not JSON' => [new MockResponse('<html>'), 'not valid'];
        yield 'not an object' => [new MockResponse('"text"'), 'not valid'];
        yield 'another client' => [new MockResponse(self::document(['client_id' => 'https://other.example/client.json'])), 'not valid'];
        yield 'no redirect URIs' => [new MockResponse(self::document(['redirect_uris' => null])), 'not valid'];
        yield 'another redirect URI' => [new MockResponse(self::document(['redirect_uris' => [['a'], 'https://assistant.example/other']])), 'redirect_uri is not in'];
        yield 'a secret only' => [new MockResponse(self::document(['token_endpoint_auth_method' => 'client_secret_basic'])), 'without a secret'];
        yield 'a key only' => [new MockResponse(self::document(['token_endpoint_auth_method' => 'private_key_jwt', 'token_endpoint_auth_methods_supported' => 'none'])), 'without a secret'];
    }

    #[DataProvider('refusedDocuments')]
    public function test_a_document_that_does_not_fit_is_refused(MockResponse $response, string $expected): void
    {
        $this->expectException(InvalidSignInRequestException::class);
        $this->expectExceptionMessage($expected);

        self::fetch($response);
    }

    public function test_the_largest_document_and_a_client_that_supports_no_secret_among_others_are_accepted(): void
    {
        self::assertSame('Assistant', self::fetch(new MockResponse(str_pad(self::document(['token_endpoint_auth_method' => 'private_key_jwt', 'token_endpoint_auth_methods_supported' => ['private_key_jwt', 'none']]), ClientMetadataFetcher::MAX_BYTES)))->name);
        self::assertSame('Assistant', self::fetch(new MockResponse(self::document(['token_endpoint_auth_method' => 'none'])))->name);
    }

    public function test_a_public_name_that_leads_to_a_private_address_is_refused(): void
    {
        $inner = new MockHttpClient(new MockResponse(self::document()));
        $client = (new NoPrivateNetworkHttpClient($inner))->withOptions(['resolve' => ['assistant.example' => '10.0.0.1']]);

        try {
            (new ClientMetadataFetcher($client))->fetch(self::ID, RedirectUri::fromString('https://assistant.example/callback'));
            self::fail();
        } catch (InvalidSignInRequestException $exception) {
            self::assertSame('The client metadata document could not be read.', $exception->getMessage());
            self::assertSame(0, $inner->getRequestsCount());
        }
    }

    private static function fetch(MockResponse $response): ClientMetadata
    {
        return (new ClientMetadataFetcher(new MockHttpClient($response)))->fetch(self::ID, RedirectUri::fromString('https://assistant.example/callback'));
    }

    private static function document(array $changes = []): string
    {
        return json_encode($changes + ['client_id' => self::ID, 'client_name' => 'Assistant', 'redirect_uris' => ['https://other.example/', 'https://assistant.example/callback']]);
    }
}
