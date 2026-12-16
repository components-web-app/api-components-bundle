<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\DataProvider\StateProvider;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Silverback\ApiComponentsBundle\Action\ChangeHistory\ChangeHistoryRouteLoader;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryAccess;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryReader;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryReaderInterface;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * @implements ProviderInterface<JsonResponse>
 */
final readonly class ChangeHistoryStateProvider implements ProviderInterface
{
    public function __construct(
        private ChangeHistoryReaderInterface $reader,
        private ChangeHistoryAccess $access,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): JsonResponse
    {
        $this->access->assertGranted();
        if (!$operation instanceof CollectionOperationInterface) {
            return self::private(new JsonResponse($this->reader->find((string) ($uriVariables['id'] ?? '')) ?? throw new NotFoundHttpException('There is no such change.')));
        }
        $request = $context['request'] ?? null;
        $query = $request instanceof Request ? $request->query : new InputBag();
        $page = $query->getString('page', '1');
        $kind = self::filter($query->get('kind'));
        if (1 !== preg_match('/\A[1-9][0-9]{0,5}\z/', $page)) {
            throw new BadRequestHttpException('page must be a positive integer.');
        }
        if (null !== $kind && !\in_array($kind, ChangeHistoryReader::KINDS, true)) {
            throw new BadRequestHttpException(\sprintf('kind must be one of %s.', implode(', ', ChangeHistoryReader::KINDS)));
        }
        [$after, $before] = self::dates($query->all()['createdAt'] ?? null);
        $result = $this->reader->list(self::filter($query->get('resource')), self::filter($query->get('user')), $kind, (int) $page, self::filter($query->all()['q'] ?? null), $after, $before);

        return self::private(new JsonResponse([
            '@id' => $this->urlGenerator->generate(ChangeHistoryRouteLoader::LIST),
            '@type' => 'ChangeHistory',
            'totalItems' => $result['totalItems'],
            'itemsPerPage' => ChangeHistoryReader::PER_PAGE,
            'page' => (int) $page,
            'entries' => $result['entries'],
        ]));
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

    private static function private(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
