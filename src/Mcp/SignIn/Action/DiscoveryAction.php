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

use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInUrls;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class DiscoveryAction
{
    public function __construct(private SignInUrls $urls)
    {
    }

    public function resource(string $path): JsonResponse
    {
        return self::answer($path, $this->urls->resourcePath(), [
            'resource' => $this->urls->endpoint(),
            'authorization_servers' => [$this->urls->issuer()],
            'scopes_supported' => SignInUrls::PERMISSIONS,
            'bearer_methods_supported' => ['header'],
        ]);
    }

    public function server(string $path): JsonResponse
    {
        return self::answer($path, $this->urls->issuerPath(), [
            'issuer' => $this->urls->issuer(),
            'authorization_endpoint' => $this->urls->authorize(),
            'token_endpoint' => $this->urls->token(),
            'scopes_supported' => SignInUrls::PERMISSIONS,
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private static function answer(string $path, string $expectedPath, array $metadata): JsonResponse
    {
        if ($path !== $expectedPath) {
            throw new NotFoundHttpException();
        }

        return new JsonResponse($metadata);
    }
}
