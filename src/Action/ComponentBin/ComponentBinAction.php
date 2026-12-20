<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Action\ComponentBin;

use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Helper\ComponentBin\BinReader;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class ComponentBinAction
{
    public const string ROUTE = 'api_components_component_bin';
    public const string PATH = '/_/component_bin';

    public function __construct(
        private BinReader $reader,
        private PublishableStatusChecker $publishableStatusChecker,
        private TokenStorageInterface $tokenStorage,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        if (null === $this->tokenStorage->getToken() || !$this->publishableStatusChecker->isPublishGranted(ComponentPosition::class)) {
            throw new AccessDeniedException('Only an account that can publish can read the bin.');
        }
        $page = $request->query->all()['page'] ?? '1';
        if (!\is_string($page) || 1 !== preg_match('/\A[1-9][0-9]{0,5}\z/', $page)) {
            throw new BadRequestHttpException('page must be a positive integer.');
        }
        $result = $this->reader->list((int) $page);

        $response = new JsonResponse([
            '@id' => $this->urlGenerator->generate(self::ROUTE),
            '@type' => 'ComponentBin',
            'totalItems' => $result['totalItems'],
            'itemsPerPage' => BinReader::PER_PAGE,
            'page' => (int) $page,
            'entries' => $result['entries'],
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
