<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn\Security;

use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInUrls;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final readonly class SignInChallenge
{
    public function __construct(private SignInUrls $urls)
    {
    }

    public function create(Request $request): JsonResponse
    {
        return new JsonResponse(['message' => 'Sign in to use this endpoint.'], 401, [
            'WWW-Authenticate' => \sprintf(
                'Bearer %sresource_metadata="%s", scope="%s"',
                $request->headers->has('Authorization') ? 'error="invalid_token", ' : '',
                $this->urls->resourceMetadata(),
                implode(' ', SignInUrls::PERMISSIONS),
            ),
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
