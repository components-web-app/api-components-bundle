<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Mcp\SignInTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Sso\SsoTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyUploadableWithAdminWrite;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\EventSubscriber\PresetSecurityHeadersSubscriber;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\UploadsTrait;
use Silverback\ApiComponentsBundle\Utility\StoredFileDisposition;

final class SecurityHeadersTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use SignInTrait;
    use SsoTrait;
    use UploadsTrait;

    private const string FRAME_POLICY = "frame-ancestors 'none'";

    public static function apiResponses(): iterable
    {
        yield 'an API Platform collection' => ['/_/pages', 200];
        yield 'an API Platform error' => ['/_/pages/00000000-0000-4000-8000-000000000000', 404];
        yield 'a bundle route' => ['/_/health', 200];
    }

    #[DataProvider('apiResponses')]
    public function test_an_api_response_is_never_sniffed(string $path, int $status): void
    {
        static::createClient()->request('GET', $path);

        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('x-content-type-options', 'nosniff');
    }

    #[DataProvider('apiResponses')]
    public function test_an_api_response_is_never_framed(string $path, int $status): void
    {
        static::createClient()->request('GET', $path);

        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('content-security-policy', self::FRAME_POLICY);
        self::assertSame('DENY', strtoupper((string) self::getClient()?->getResponse()?->headers->get('x-frame-options')));
    }

    #[DataProvider('apiResponses')]
    public function test_an_api_response_whose_url_carries_no_secret_keeps_the_referrer_policy_of_the_application(string $path, int $status): void
    {
        static::createClient()->request('GET', $path);

        self::assertResponseStatusCodeSame($status);
        self::assertResponseNotHasHeader('referrer-policy');
    }

    public function test_an_html_page_that_is_not_the_bundles_is_never_sniffed_and_left_to_the_application_to_frame(): void
    {
        static::createClient()->request('GET', '/docs', ['headers' => ['accept' => 'text/html']]);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('content-type', 'text/html; charset=UTF-8');
        self::assertResponseHeaderSame('x-content-type-options', 'nosniff');
        self::assertResponseNotHasHeader('content-security-policy');
        self::assertResponseNotHasHeader('x-frame-options');
    }

    public static function emailLinks(): iterable
    {
        yield 'the email verification link' => ['/verify-email/nobody/a-token'];
        yield 'the new email confirmation link' => ['/confirm-email/nobody/new@example.com/a-token'];
    }

    #[DataProvider('emailLinks')]
    public function test_an_email_link_sends_no_referrer(string $path): void
    {
        static::createClient()->request('GET', $path);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('referrer-policy', 'no-referrer');
    }

    #[DataProvider('emailLinks')]
    public function test_an_email_link_answered_as_html_by_the_bundle_is_never_framed_or_sniffed(string $path): void
    {
        static::createClient()->request('GET', $path);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('content-type', 'text/html; charset=UTF-8');
        self::assertResponseHeaderSame('x-content-type-options', 'nosniff');
        self::assertResponseHeaderSame('content-security-policy', self::FRAME_POLICY);
        self::assertResponseHeaderSame('x-frame-options', 'DENY');
    }

    public function test_the_assistant_authorization_sends_no_referrer_even_when_it_is_refused(): void
    {
        $client = self::createSignInClient();

        $response = self::requestAuthorization($client, ['response_type' => 'token']);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('no-referrer', $response->getHeaders(false)['referrer-policy'][0]);
        self::assertSame(self::FRAME_POLICY, $response->getHeaders(false)['content-security-policy'][0]);
        self::assertSame('DENY', $response->getHeaders(false)['x-frame-options'][0]);
    }

    public function test_the_assistant_consent_request_and_decision_send_no_referrer(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        $id = self::startAuthorization($client);
        $path = '/_/assistant_authorization_requests/' . $id;

        $request = $client->request('GET', $path);
        $decision = $client->request('POST', $path . '/decision', self::json(['approved' => true, 'csrfToken' => $request->toArray()['csrfToken']]));

        self::assertSame([200, 200], [$request->getStatusCode(), $decision->getStatusCode()]);
        self::assertSame(['no-referrer', 'no-referrer'], [$request->getHeaders()['referrer-policy'][0], $decision->getHeaders()['referrer-policy'][0]]);
        self::assertSame([self::FRAME_POLICY, self::FRAME_POLICY], [$request->getHeaders()['content-security-policy'][0], $decision->getHeaders()['content-security-policy'][0]]);
    }

    public function test_the_assistant_token_endpoint_sends_no_referrer(): void
    {
        $client = self::createSignInClient();

        $response = self::requestToken($client, ['grant_type' => 'authorization_code', 'code' => 'not-a-code']);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('no-referrer', $response->getHeaders(false)['referrer-policy'][0]);
        self::assertSame('nosniff', $response->getHeaders(false)['x-content-type-options'][0]);
    }

    public static function ssoRoutesWithSecretsInTheirUrl(): iterable
    {
        yield 'the start, redirecting to the provider with the state' => ['GET', '/sso/google/start', 302];
        yield 'the callback, carrying the code and state' => ['GET', '/sso/google/callback?code=provider-code&state=a-state', 302];
        yield 'the link start, answering the authorization URL' => ['POST', '/sso/google/link', 401];
        yield 'the reauthentication start, answering the authorization URL' => ['POST', '/sso/google/reauthenticate', 401];
    }

    #[DataProvider('ssoRoutesWithSecretsInTheirUrl')]
    public function test_an_sso_route_carrying_a_secret_sends_no_referrer(string $method, string $path, int $status): void
    {
        $client = self::ssoClient();

        $client->request($method, self::API . $path, 'POST' === $method ? ['json' => []] : []);

        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('referrer-policy', 'no-referrer');
        self::assertResponseHeaderSame('content-security-policy', self::FRAME_POLICY);
        self::assertResponseHeaderSame('x-content-type-options', 'nosniff');
    }

    public function test_the_sso_provider_list_keeps_the_referrer_policy_of_the_application(): void
    {
        self::ssoClient()->request('GET', self::API . '/sso/providers');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseNotHasHeader('referrer-policy');
    }

    public function test_an_upload_download_streamed_as_binary_is_never_sniffed_framed_or_run(): void
    {
        $client = static::createClient();
        $resource = self::createUploadable(new DummyUploadableWithAdminWrite());

        $client->request('GET', self::iriOf($resource) . '/download/file');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('content-type', 'image/png');
        self::assertResponseHeaderSame('x-content-type-options', 'nosniff');
        self::assertResponseHeaderSame('content-security-policy', StoredFileDisposition::CONTENT_SECURITY_POLICY);
        self::assertResponseHeaderSame('x-frame-options', 'DENY');
    }

    public function test_a_security_header_the_application_already_set_is_kept(): void
    {
        static::createClient()->request('GET', '/verify-email/nobody/a-token', ['headers' => [PresetSecurityHeadersSubscriber::REQUEST_HEADER => '1']]);

        self::assertResponseStatusCodeSame(404);
        foreach (PresetSecurityHeadersSubscriber::HEADERS as $name => $value) {
            self::assertResponseHeaderSame($name, $value);
        }
    }
}
