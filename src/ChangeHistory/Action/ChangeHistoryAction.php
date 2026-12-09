<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\ChangeHistory\Action;

use Silverback\ApiComponentsBundle\ChangeHistory\ChangeHistoryReader;
use Silverback\ApiComponentsBundle\ChangeHistory\ChangeHistoryRouteLoader;
use Silverback\ApiComponentsBundle\ChangeHistory\ChangeHistoryUndo;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Mcp\ToolRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class ChangeHistoryAction
{
    private const array JSON_TYPES = ['json', 'jsonld'];

    public function __construct(
        private ChangeHistoryReader $reader,
        private ChangeHistoryUndo $undo,
        private PublishableStatusChecker $publishableStatusChecker,
        private TokenStorageInterface $tokenStorage,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function list(Request $request): Response
    {
        $this->assertGranted();
        $query = $request->query;
        $page = $query->getString('page', '1');
        $kind = self::filter($query->get('kind'));
        if (1 !== preg_match('/\A[1-9][0-9]{0,5}\z/', $page)) {
            throw new BadRequestHttpException('page must be a positive integer.');
        }
        if (null !== $kind && !\in_array($kind, ChangeHistoryReader::KINDS, true)) {
            throw new BadRequestHttpException(\sprintf('kind must be one of %s.', implode(', ', ChangeHistoryReader::KINDS)));
        }
        $isReadByTool = ToolRequest::isReadByTool($request);
        $result = $this->reader->list(self::filter($query->get('resource')), $isReadByTool ? null : self::filter($query->get('user')), $kind, (int) $page, $isReadByTool, $isReadByTool && 'true' === self::filter($query->get('mine')));

        return self::private(new JsonResponse([
            '@id' => $this->urlGenerator->generate(ChangeHistoryRouteLoader::LIST),
            '@type' => 'ChangeHistory',
            'totalItems' => $result['totalItems'],
            'itemsPerPage' => ChangeHistoryReader::PER_PAGE,
            'page' => (int) $page,
            'entries' => $result['entries'],
        ]));
    }

    public function read(Request $request, string $id): Response
    {
        $this->assertGranted();

        return self::private(new JsonResponse($this->reader->find($id, false, ToolRequest::isReadByTool($request)) ?? throw new NotFoundHttpException('There is no such change.')));
    }

    public function undo(Request $request, string $id): Response
    {
        $this->assertGranted();
        if (!\in_array($request->getContentTypeFormat(), self::JSON_TYPES, true)) {
            throw new UnsupportedMediaTypeHttpException('Send the undo as JSON.');
        }

        return self::private($this->undo->undo($id));
    }

    private function assertGranted(): void
    {
        if (null === $this->tokenStorage->getToken() || !$this->publishableStatusChecker->isGranted(Page::class)) {
            throw new AccessDeniedException('Only an admin who can publish can read and undo the change history.');
        }
    }

    private static function filter(mixed $value): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (!\is_string($value)) {
            throw new BadRequestHttpException('A filter must be a single value.');
        }

        return $value;
    }

    private static function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
