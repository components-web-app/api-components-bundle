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
use Silverback\ApiComponentsBundle\ChangeHistory\ChangeHistoryRestore;
use Silverback\ApiComponentsBundle\ChangeHistory\ChangeHistoryRouteLoader;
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
        private ChangeHistoryRestore $restore,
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
        [$after, $before] = self::dates($query->all()['createdAt'] ?? null);
        $result = $this->reader->list(self::filter($query->get('resource')), $isReadByTool ? null : self::filter($query->get('user')), $kind, (int) $page, $isReadByTool, $isReadByTool && 'true' === self::filter($query->get('mine')), self::filter($query->all()['q'] ?? null), $after, $before);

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

    public function preview(Request $request, string $id): Response
    {
        $this->assertGranted();

        return $this->restore->preview($id);
    }

    public function restore(Request $request, string $id): Response
    {
        $this->assertGranted();
        if (!\in_array($request->getContentTypeFormat(), self::JSON_TYPES, true)) {
            throw new UnsupportedMediaTypeHttpException('Send the restore as JSON.');
        }

        return $this->restore->restore($id);
    }

    private function assertGranted(): void
    {
        if (null === $this->tokenStorage->getToken() || !$this->publishableStatusChecker->isGranted(Page::class)) {
            throw new AccessDeniedException('Only an account that can edit drafts can read and restore the change history.');
        }
    }

    /**
     * @return array{?\DateTimeImmutable, ?\DateTimeImmutable}
     */
    private static function dates(mixed $value): array
    {
        if (null === $value || '' === $value) {
            return [null, null];
        }
        if (!\is_array($value) || [] !== array_diff(array_keys($value), ['after', 'before'])) {
            throw new BadRequestHttpException('createdAt takes only after and before.');
        }

        return [self::date($value, 'after'), self::date($value, 'before')];
    }

    /**
     * @param array<array-key, mixed> $dates
     */
    private static function date(array $dates, string $bound): ?\DateTimeImmutable
    {
        $value = self::filter($dates[$bound] ?? null);
        if (null === $value) {
            return null;
        }
        $format = str_contains($value, '.') ? 'Y-m-d\\TH:i:s.uP' : 'Y-m-d\\TH:i:sP';
        $date = 1 === preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/', $value) ? \DateTimeImmutable::createFromFormat('!' . $format, $value) : false;
        $errors = \DateTimeImmutable::getLastErrors();
        if (false === $date || (false !== $errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new BadRequestHttpException(\sprintf('createdAt[%s] must be an RFC 3339 date and time.', $bound));
        }

        return $date;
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
