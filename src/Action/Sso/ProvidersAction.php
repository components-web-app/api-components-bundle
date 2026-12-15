<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Action\Sso;

use Silverback\ApiComponentsBundle\Helper\Sso\SsoProviders;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoUrls;
use Symfony\Component\HttpFoundation\JsonResponse;

final readonly class ProvidersAction
{
    public const int MAX_AGE = 300;

    public function __construct(private SsoProviders $providers, private SsoUrls $urls)
    {
    }

    public function __invoke(): JsonResponse
    {
        $providers = [];
        foreach ($this->providers->all() as $provider) {
            $providers[] = ['id' => $provider->id(), 'name' => $provider->label(), 'preset' => SsoProviders::preset($provider->id()), 'startUrl' => $this->urls->start($provider->id())];
        }
        $response = new JsonResponse(['providers' => $providers]);
        $response->setPublic();
        $response->setMaxAge(self::MAX_AGE);
        $response->setSharedMaxAge(self::MAX_AGE);

        return $response;
    }
}
