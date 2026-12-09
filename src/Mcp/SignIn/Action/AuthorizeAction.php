<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn\Action;

use Silverback\ApiComponentsBundle\Mcp\SignIn\AuthorizationRequests;
use Silverback\ApiComponentsBundle\Mcp\SignIn\ClientMetadataFetcher;
use Silverback\ApiComponentsBundle\Mcp\SignIn\InvalidSignInRequestException;
use Silverback\ApiComponentsBundle\Mcp\SignIn\RedirectUri;
use Silverback\ApiComponentsBundle\Mcp\SignIn\RequestLimiter;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInUrls;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final readonly class AuthorizeAction
{
    public const string COOKIE_PREFIX = '__Host-cwa-assistant-';
    private const int MAX_STATE_LENGTH = 2000;

    public function __construct(
        private RequestLimiter $limiter,
        private ClientMetadataFetcher $metadataFetcher,
        private AuthorizationRequests $requests,
        private SignInUrls $urls,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        try {
            $this->limiter->consume($request);

            return $this->start($request->query->all());
        } catch (InvalidSignInRequestException $exception) {
            return self::page($exception->getMessage(), 400);
        } catch (TooManyRequestsHttpException $exception) {
            return self::page($exception->getMessage(), 429, $exception->getHeaders());
        }
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private function start(array $query): Response
    {
        $redirectUri = RedirectUri::fromString(self::text($query, 'redirect_uri'));
        $codeChallenge = self::text($query, 'code_challenge');
        $state = isset($query['state']) ? self::text($query, 'state') : null;
        $error = match (true) {
            'code' !== self::text($query, 'response_type') => 'The response_type must be code.',
            null === $redirectUri => 'The redirect_uri must be an https address, or an http address on this computer.',
            'S256' !== self::text($query, 'code_challenge_method') || 1 !== preg_match('/\A[A-Za-z0-9_-]{43}\z/', $codeChallenge) => 'A code_challenge using S256 is required.',
            $this->urls->endpoint() !== self::text($query, 'resource') => 'The resource must be the address of this MCP endpoint.',
            null !== $state && (\strlen($state) > self::MAX_STATE_LENGTH || 1 !== preg_match('/\A[\x20-\x7e]*\z/', $state)) => 'The state is not valid.',
            default => null,
        };
        if (null !== $error) {
            throw new InvalidSignInRequestException($error);
        }

        $client = $this->metadataFetcher->fetch(self::text($query, 'client_id'), $redirectUri);
        $secret = AuthorizationRequests::randomValue();
        $authorizationRequest = $this->requests->create($secret, $client, $redirectUri, $codeChallenge, $state, $this->urls->endpoint());

        $response = new RedirectResponse($this->urls->connect($authorizationRequest->id), 302, ['Referrer-Policy' => 'no-referrer']);
        $response->headers->setCookie(new Cookie(self::COOKIE_PREFIX . $authorizationRequest->id, $secret, time() + AuthorizationRequests::LIFETIME_SECONDS, '/', null, true, true, false, Cookie::SAMESITE_STRICT));

        return $response;
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private static function text(array $query, string $name): string
    {
        $value = $query[$name] ?? null;

        return \is_string($value) ? $value : throw new InvalidSignInRequestException(\sprintf('The %s is missing or is not text.', $name));
    }

    /**
     * @param array<string, string|int> $headers
     */
    private static function page(string $message, int $status, array $headers = []): Response
    {
        return new Response('This assistant could not be connected. ' . $message, $status, ['Content-Type' => 'text/plain; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff'] + $headers);
    }
}
